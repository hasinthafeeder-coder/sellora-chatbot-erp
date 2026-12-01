<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Enums\BusinessFaqStatus;
use App\Domain\Chatbot\Models\BusinessFaq;
use App\Domain\Chatbot\Models\BusinessFaqPendingQuestion;
use App\Domain\Chatbot\Services\FaqLearningService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chatbot\AnswerPendingFaqRequest;
use App\Http\Requests\Chatbot\StoreBusinessFaqRequest;
use App\Http\Requests\Chatbot\UpdateBusinessFaqRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class BusinessFaqController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly FaqLearningService $faqLearning,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', BusinessFaq::class);

        $business = $this->requireBusiness();
        $tab = $this->resolveTab((string) $request->query('tab', 'review'));

        $pending = null;
        $dismissed = null;
        $faqs = null;
        $editingFaq = null;
        $reviewingPending = null;

        if ($tab === 'review') {
            $pending = $this->faqLearning->paginatePending($business);
            $reviewId = $request->query('pending');
            if (is_numeric($reviewId)) {
                $reviewingPending = $this->faqLearning->findPendingForBusiness($business, (int) $reviewId);
            }
        } elseif ($tab === 'dismissed') {
            $dismissed = $this->faqLearning->paginateDismissed($business);
        } else {
            $statusFilter = $this->resolveStatusFilter($request->query('status'));
            $faqs = $this->faqLearning->paginateFaqs(
                $business,
                is_string($request->query('q')) ? $request->query('q') : null,
                $statusFilter,
            );
            $editId = $request->query('edit');
            if (is_numeric($editId)) {
                $editingFaq = $this->faqLearning->findFaqForBusiness($business, (int) $editId);
            }
        }

        return view('chatbot.faqs', [
            'business' => $business,
            'tab' => $tab,
            'pending' => $pending,
            'dismissed' => $dismissed,
            'faqs' => $faqs,
            'editingFaq' => $editingFaq,
            'reviewingPending' => $reviewingPending,
            'statusFilter' => $request->query('status'),
            'search' => $request->query('q'),
        ]);
    }

    public function store(StoreBusinessFaqRequest $request): RedirectResponse
    {
        $this->authorize('manage', BusinessFaq::class);

        $business = $this->requireBusiness();
        $user = $request->user();
        abort_unless($user !== null, 403);

        try {
            $faq = $this->faqLearning->createFaq($business, $request->faqAttributes(), $user);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['faq' => $exception->getMessage()]);
        }

        $message = $faq->isActive()
            ? 'FAQ approved and activated.'
            : 'FAQ saved as draft.';

        return redirect()
            ->route('chatbot.faqs.index', ['tab' => 'saved'])
            ->with('success', $message);
    }

    public function update(UpdateBusinessFaqRequest $request, BusinessFaq $faq): RedirectResponse
    {
        $this->authorize('update', $faq);

        $business = $this->requireBusiness();

        try {
            $updated = $this->faqLearning->updateFaq($faq, $request->faqAttributes(), $business);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['faq' => $exception->getMessage()]);
        }

        $message = $updated->isActive()
            ? 'FAQ updated.'
            : 'FAQ updated and set to draft. Approve again to activate.';

        return redirect()
            ->route('chatbot.faqs.index', ['tab' => 'saved', 'edit' => $updated->id])
            ->with('success', $message);
    }

    public function activate(Request $request, BusinessFaq $faq): RedirectResponse
    {
        $this->authorize('update', $faq);

        $business = $this->requireBusiness();
        $user = $request->user();
        abort_unless($user !== null, 403);

        try {
            $this->faqLearning->approveAndActivate($faq, $business, $user);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['faq' => $exception->getMessage()]);
        }

        return redirect()
            ->route('chatbot.faqs.index', ['tab' => 'saved'])
            ->with('success', 'FAQ approved and activated.');
    }

    public function deactivate(BusinessFaq $faq): RedirectResponse
    {
        $this->authorize('update', $faq);

        $business = $this->requireBusiness();

        try {
            $this->faqLearning->deactivate($faq, $business);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['faq' => $exception->getMessage()]);
        }

        return redirect()
            ->route('chatbot.faqs.index', ['tab' => 'saved'])
            ->with('success', 'FAQ deactivated. It will not answer customers until re-approved.');
    }

    public function archive(BusinessFaq $faq): RedirectResponse
    {
        $this->authorize('update', $faq);

        $business = $this->requireBusiness();

        try {
            $this->faqLearning->archive($faq, $business);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['faq' => $exception->getMessage()]);
        }

        return redirect()
            ->route('chatbot.faqs.index', ['tab' => 'saved'])
            ->with('success', 'FAQ archived.');
    }

    public function answerPending(
        AnswerPendingFaqRequest $request,
        BusinessFaqPendingQuestion $pending,
    ): RedirectResponse {
        $this->authorize('updatePending', $pending);

        $business = $this->requireBusiness();
        $user = $request->user();
        abort_unless($user !== null, 403);

        $activate = $request->input('action') === 'activate';

        try {
            if ($activate) {
                $this->faqLearning->approvePendingAsFaq($pending, $business, $user, $request->faqAttributes(), true);
                $message = 'Answer approved and activated for future customers.';
            } else {
                $this->faqLearning->savePendingAsDraftFaq($pending, $business, $user, $request->faqAttributes());
                $message = 'FAQ saved as draft. Activate it when ready.';
            }
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['faq' => $exception->getMessage()]);
        }

        return redirect()
            ->route('chatbot.faqs.index', ['tab' => $activate ? 'saved' : 'review'])
            ->with('success', $message);
    }

    public function dismissPending(Request $request, BusinessFaqPendingQuestion $pending): RedirectResponse
    {
        $this->authorize('updatePending', $pending);

        $business = $this->requireBusiness();
        $user = $request->user();
        abort_unless($user !== null, 403);

        try {
            $this->faqLearning->dismissPending($pending, $business, $user);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['faq' => $exception->getMessage()]);
        }

        return redirect()
            ->route('chatbot.faqs.index', ['tab' => 'review'])
            ->with('success', 'Question dismissed. No FAQ was created.');
    }

    private function requireBusiness(): \App\Domain\Businesses\Models\Business
    {
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        return $business;
    }

    private function resolveTab(string $tab): string
    {
        return in_array($tab, ['review', 'saved', 'dismissed'], true) ? $tab : 'review';
    }

    private function resolveStatusFilter(mixed $status): ?BusinessFaqStatus
    {
        if (! is_string($status) || $status === '' || $status === 'all') {
            return null;
        }

        return BusinessFaqStatus::tryFrom($status);
    }
}
