<?php

declare(strict_types=1);

namespace App\Http\Requests\CardIssuance;

use App\Domain\CardIssuance\Providers\CardholderProfile;
use App\Domain\CardIssuance\Providers\Lepo\LepoCardOnboarding;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Cardholder form for the provider-neutral onboarding: the names, email and
 * phone, the country of residence and nationality (our rule refuses US
 * residents and US nationals), and the identity-check questionnaire. Fields
 * an older app may still send (birthday, address, zip_code) are ignored.
 */
class CreateCardholderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...$this->personalRules(), ...CardholderQuestionnaireRequest::questionnaireRules()];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function personalRules(): array
    {
        return [
            'first_name'  => ['required', 'string', 'max:' . LepoCardOnboarding::NAME_MAX_LENGTH],
            'last_name'   => ['required', 'string', 'max:' . LepoCardOnboarding::NAME_MAX_LENGTH],
            'email'       => ['required', 'email', 'max:255'],
            'phone'       => ['required', 'string', 'regex:/^\+[1-9][0-9]{6,14}$/'],
            'country'     => ['required', 'string', 'regex:/^[A-Za-z]{2}$/'],
            'nationality' => ['required', 'string', 'regex:/^[A-Za-z]{2}$/'],
        ];
    }

    public function toProfile(): CardholderProfile
    {
        $value = fn (string $key): string => trim((string) $this->validated($key));

        return new CardholderProfile(
            firstName: $value('first_name'),
            lastName: $value('last_name'),
            email: $value('email'),
            phone: $value('phone'),
            country: strtoupper($value('country')),
            nationality: strtoupper($value('nationality')),
            occupation: $value('occupation'),
            annualSalary: $value('annual_salary'),
            accountPurpose: $value('account_purpose'),
            expectedMonthlyVolume: $value('expected_monthly_volume'),
            documentIssueDate: $value('document_issue_date'),
        );
    }
}
