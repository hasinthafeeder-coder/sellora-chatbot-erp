<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chatbot\UpdateBusinessKnowledgeRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

class BusinessKnowledgeController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly BusinessKnowledgeService $knowledge,
    ) {}

    public function edit(): View
    {
        $this->authorize('viewAny', BusinessKnowledge::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $record = $this->knowledge->findForBusiness($business);

        return view('chatbot.knowledge', [
            'business' => $business,
            'knowledge' => $record,
            'faqs' => $this->faqsForForm($record),
        ]);
    }

    public function update(UpdateBusinessKnowledgeRequest $request): RedirectResponse
    {
        $this->authorize('manage', BusinessKnowledge::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        try {
            $this->knowledge->upsert($business, $request->knowledgeAttributes());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['knowledge' => $exception->getMessage()]);
        }

        return redirect()
            ->route('chatbot.knowledge.edit')
            ->with('success', 'Business knowledge saved.');
    }

    /**
     * @return list<array{question: string, answer: string}>
     */
    private function faqsForForm(?BusinessKnowledge $record): array
    {
        $faqs = $record?->faqs ?? [];

        if ($faqs === []) {
            return [
                ['question' => '', 'answer' => ''],
            ];
        }

        return array_values($faqs);
    }
}
