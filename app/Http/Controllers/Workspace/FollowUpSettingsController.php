<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\FollowUps\Services\FollowUpSettingsService;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class FollowUpSettingsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly FollowUpSettingsService $settings,
    ) {}

    public function edit(): View
    {
        $this->authorize('viewAny', ChatbotSetting::class);

        $business = $this->businessContext->business();

        return view('follow-ups.settings', [
            'setting' => $this->settings->forBusiness($business),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorize('manage', ChatbotSetting::class);

        $validated = $request->validate([
            'is_enabled' => ['nullable', 'boolean'],
            'delay_minutes' => ['required', 'integer', 'min:15', 'max:10080'],
            'max_follow_ups' => ['required', 'integer', 'min:1', 'max:3'],
            'message_template' => ['nullable', 'string', 'max:1000'],
            'working_hours_start' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}$/'],
            'working_hours_end' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}$/'],
            'cancel_on_order' => ['nullable', 'boolean'],
        ]);

        try {
            $this->settings->update($this->businessContext->business(), [
                'is_enabled' => $request->boolean('is_enabled'),
                'delay_minutes' => (int) $validated['delay_minutes'],
                'max_follow_ups' => (int) $validated['max_follow_ups'],
                'message_template' => $validated['message_template'] ?? null,
                'working_hours_start' => $validated['working_hours_start'] ?? null,
                'working_hours_end' => $validated['working_hours_end'] ?? null,
                'cancel_on_order' => $request->boolean('cancel_on_order'),
            ]);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['message_template' => $exception->getMessage()]);
        }

        return redirect()
            ->route('follow-ups.settings')
            ->with('success', 'Follow-up settings saved.');
    }
}
