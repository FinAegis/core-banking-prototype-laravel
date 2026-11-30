<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;

#[OA\Tag(
    name: 'Financial Institution Applications',
    description: 'Integration interest form for financial institutions'
)]
class FinancialInstitutionApplicationController extends Controller
{
    public const SUCCESS_MESSAGE = 'Thank you. Your message was received. This is an open-source project, so we cannot promise a reply. For questions, please open a GitHub discussion.';

        #[OA\Get(
            path: '/fi-application',
            operationId: 'financialInstitutionApplicationsShow',
            tags: ['Financial Institution Applications'],
            summary: 'Show application form',
            description: 'Returns the integration interest form for financial institutions'
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function show()
    {
        return view('financial-institutions.apply');
    }

        #[OA\Post(
            path: '/fi-application',
            operationId: 'financialInstitutionApplicationsSubmit',
            tags: ['Financial Institution Applications'],
            summary: 'Submit application',
            description: 'Submits the integration interest form. Sending it does not create a partnership.'
        )]
    #[OA\Response(
        response: 201,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    public function submit(Request $request)
    {
        $validated = $request->validate(
            [
                'institution_name'       => 'required|string|max:255',
                'country'                => 'required|string|max:255',
                'contact_name'           => 'required|string|max:255',
                'contact_email'          => 'required|email|max:255',
                'technical_capabilities' => 'required|string|min:50|max:5000',
                'regulatory_compliance'  => 'required|string|min:50|max:5000',
                'partnership_vision'     => 'nullable|string|max:5000',
                'terms'                  => 'required|accepted',
            ],
            [
                'terms.required'             => 'Please tick the box to confirm the statement.',
                'terms.accepted'             => 'Please tick the box to confirm the statement.',
                'technical_capabilities.min' => 'Please describe your systems in at least 50 characters.',
                'regulatory_compliance.min'  => 'Please describe your licences and regulation in at least 50 characters.',
            ]
        );

        // The form is an expression of interest only. Nothing is stored or
        // emailed, so the reply below promises nothing either.
        Log::info(
            'Integration interest form received',
            [
                'institution' => $validated['institution_name'],
                'country'     => $validated['country'],
                'contact'     => $validated['contact_name'],
                'email'       => $validated['contact_email'],
            ]
        );

        return redirect()
            ->route('financial-institutions.apply')
            ->with('success', self::SUCCESS_MESSAGE);
    }
}
