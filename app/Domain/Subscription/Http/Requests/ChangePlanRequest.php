<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ChangePlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * The Stripe plan key (monthly_pro, annual_pro) for an accepted plan name.
     */
    public static function stripePlan(string $plan): string
    {
        return match ($plan) {
            'pro_monthly' => 'monthly_pro',
            'pro_annual'  => 'annual_pro',
            default       => $plan,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The app's names (pro_monthly, pro_annual) and the older ones.
            // Stripe has no six-month price.
            'plan'              => ['required', 'string', 'in:monthly_pro,annual_pro,pro_monthly,pro_annual'],
            'prorationBehavior' => ['nullable', 'string', 'in:create_prorations,none'],
        ];
    }
}
