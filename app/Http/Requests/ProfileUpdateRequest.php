<?php

namespace App\Http\Requests;

use App\Enums\LoginLandingPage;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $landingPage = ['required', 'string', Rule::in(array_column(LoginLandingPage::cases(), 'value'))];

        // v2 の画面では、AD 由来の利用者の氏名とメールは閲覧のみ。送られてきても採らない（次のログインで AD の値に戻るため。#671）。
        if (config('ledgerleap.features.ledger_v2') && $this->user()->isManagedByAd()) {
            return ['login_landing_page' => $landingPage];
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            // login_landing_page のバリデーション
            'login_landing_page' => $landingPage,

        ];
    }

    /**
     * v2 の画面の誤りの文。旧の画面は既定の文のまま。
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        if (! config('ledgerleap.features.ledger_v2')) {
            return [];
        }

        return [
            'name.required' => __('ledger.profile_v2.account.name_required'),
            'email.required' => __('ledger.profile_v2.account.email_required'),
            'email.email' => __('ledger.profile_v2.account.email_invalid'),
        ];
    }
}
