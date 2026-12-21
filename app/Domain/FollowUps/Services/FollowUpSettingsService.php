<?php

namespace App\Domain\FollowUps\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\FollowUps\Models\ConversationFollowUpSetting;
use InvalidArgumentException;

class FollowUpSettingsService
{
    public function forBusiness(Business $business): ConversationFollowUpSetting
    {
        return ConversationFollowUpSetting::query()->firstOrCreate(
            ['business_id' => $business->id],
            [
                'is_enabled' => false,
                'delay_minutes' => 60,
                'max_follow_ups' => 1,
                'message_template' => null,
                'working_hours_start' => '09:00',
                'working_hours_end' => '18:00',
                'cancel_on_order' => true,
            ],
        );
    }

    /**
     * @param  array{
     *     is_enabled?: bool,
     *     delay_minutes?: int,
     *     max_follow_ups?: int,
     *     message_template?: ?string,
     *     working_hours_start?: ?string,
     *     working_hours_end?: ?string,
     *     cancel_on_order?: bool
     * }  $input
     */
    public function update(Business $business, array $input): ConversationFollowUpSetting
    {
        $setting = $this->forBusiness($business);

        if (array_key_exists('delay_minutes', $input)) {
            $delay = (int) $input['delay_minutes'];
            if ($delay < 15 || $delay > 10080) {
                throw new InvalidArgumentException('Follow-up delay must be between 15 minutes and 7 days.');
            }
            $setting->delay_minutes = $delay;
        }

        if (array_key_exists('max_follow_ups', $input)) {
            $max = (int) $input['max_follow_ups'];
            if ($max < 1 || $max > 3) {
                throw new InvalidArgumentException('Max follow-ups must be between 1 and 3.');
            }
            $setting->max_follow_ups = $max;
        }

        if (array_key_exists('is_enabled', $input)) {
            $setting->is_enabled = (bool) $input['is_enabled'];
        }

        if (array_key_exists('cancel_on_order', $input)) {
            $setting->cancel_on_order = (bool) $input['cancel_on_order'];
        }

        if (array_key_exists('message_template', $input)) {
            $template = $input['message_template'];
            $setting->message_template = is_string($template) && trim($template) !== ''
                ? trim($template)
                : null;
        }

        foreach (['working_hours_start', 'working_hours_end'] as $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            if ($value === null || $value === '') {
                $setting->{$field} = null;
                continue;
            }
            if (! is_string($value) || ! preg_match('/^\d{2}:\d{2}$/', $value)) {
                throw new InvalidArgumentException('Working hours must use HH:MM format.');
            }
            $setting->{$field} = $value;
        }

        $setting->save();

        return $setting->refresh();
    }
}
