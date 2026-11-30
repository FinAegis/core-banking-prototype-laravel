<?php

namespace Tests\Feature;

use App\Http\Controllers\FinancialInstitutionApplicationController;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FinancialInstitutionApplicationTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private function validForm(): array
    {
        return [
            'institution_name'       => 'Test Bank Ltd',
            'country'                => 'Germany',
            'contact_name'           => 'John Doe',
            'contact_email'          => 'john.doe@example.com',
            'technical_capabilities' => 'We have a REST API with OAuth 2.0 authentication that returns JSON data.',
            'regulatory_compliance'  => 'We hold a banking licence and are supervised by the national regulator.',
            'partnership_vision'     => 'We would like to try the open-source wallet module with our accounts.',
            'terms'                  => '1',
        ];
    }

    #[Test]
    public function it_shows_the_integration_interest_form(): void
    {
        $response = $this->get('/financial-institutions/apply');

        $response->assertStatus(200);
        $response->assertSee('<title>Integration Interest Form - ' . config('brand.name') . '</title>', false);
        $response->assertSee('What an integration usually needs');
        $response->assertSee('Technical Requirements');
        $response->assertSee('Legal Requirements');
        $response->assertSee('Sending this form does not create a partnership or any obligation for either side.');
        $response->assertSee('Read the <a href="' . route('legal.privacy') . '"', false);
        $response->assertSee('<link rel="canonical" href="' . url('/financial-institutions/apply') . '">', false);
    }

    #[Test]
    public function it_no_longer_presents_a_partner_programme(): void
    {
        $response = $this->get('/financial-institutions/apply');

        $response->assertDontSee('Partner Institution Application');
        $response->assertDontSee('Partnership Requirements');
        $response->assertDontSee('Financial Requirements');
        $response->assertDontSee('Insurance Requirements');
        $response->assertDontSee('assets under management');
        $response->assertDontSee('Deposit insurance');
        $response->assertDontSee('99.9% uptime');
        $response->assertDontSee('ISO 27001');
        $response->assertDontSee('due diligence');
        $response->assertDontSee('name="financial_strength"', false);
        $response->assertDontSee('name="insurance_coverage"', false);
    }

    #[Test]
    public function it_accepts_a_valid_form_without_promising_a_review(): void
    {
        $response = $this->post('/financial-institutions/submit', $this->validForm());

        $response->assertRedirect('/financial-institutions/apply');
        $response->assertSessionHas('success', FinancialInstitutionApplicationController::SUCCESS_MESSAGE);
        $this->assertStringContainsString('we cannot promise a reply', FinancialInstitutionApplicationController::SUCCESS_MESSAGE);
    }

    #[Test]
    public function it_no_longer_asks_for_financial_strength_or_insurance(): void
    {
        $form = $this->validForm();
        unset($form['partnership_vision']);

        $response = $this->post('/financial-institutions/submit', $form);

        $response->assertSessionHasNoErrors();
        $response->assertSessionMissing('errors');
    }

    #[Test]
    public function it_validates_required_fields(): void
    {
        $response = $this->post('/financial-institutions/submit', []);

        $response->assertSessionHasErrors([
            'institution_name',
            'country',
            'contact_name',
            'contact_email',
            'technical_capabilities',
            'regulatory_compliance',
            'terms',
        ]);
        $response->assertSessionDoesntHaveErrors(['financial_strength', 'insurance_coverage', 'partnership_vision']);
    }

    #[Test]
    public function it_validates_email_format(): void
    {
        $response = $this->post('/financial-institutions/submit', array_merge($this->validForm(), [
            'contact_email' => 'invalid-email',
        ]));

        $response->assertSessionHasErrors(['contact_email']);
    }

    #[Test]
    public function it_validates_minimum_text_length(): void
    {
        $response = $this->post('/financial-institutions/submit', array_merge($this->validForm(), [
            'technical_capabilities' => 'Too short',
            'regulatory_compliance'  => 'Too short',
        ]));

        $response->assertSessionHasErrors([
            'technical_capabilities',
            'regulatory_compliance',
        ]);
    }

    #[Test]
    public function it_requires_the_confirmation_box(): void
    {
        $form = $this->validForm();
        unset($form['terms']);

        $response = $this->post('/financial-institutions/submit', $form);

        $response->assertSessionHasErrors(['terms' => 'Please tick the box to confirm the statement.']);
    }
}
