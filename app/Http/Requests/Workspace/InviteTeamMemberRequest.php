<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Users\Enums\BusinessPermission;
use App\Domain\Users\Enums\BusinessRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InviteTeamMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(BusinessPermission::TeamManage->value) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', Rule::enum(BusinessRole::class)->only(BusinessRole::assignable())],
        ];
    }
}
