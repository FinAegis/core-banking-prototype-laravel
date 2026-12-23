<?php

namespace App\Http\Controllers\API\Fraud;

use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Fraud\Models\FraudCase;
use App\Domain\Fraud\Services\FraudCaseService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\StaffRoles;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[OA\Tag(
    name: 'Fraud Cases',
    description: 'Fraud case management, investigation, and resolution'
)]
class FraudCaseController extends Controller
{
    private FraudCaseService $caseService;

    public function __construct(FraudCaseService $caseService)
    {
        $this->caseService = $caseService;
    }

        #[OA\Get(
            path: '/api/fraud/cases',
            operationId: 'fraudCasesIndex',
            tags: ['Fraud Cases'],
            summary: 'List fraud cases',
            description: 'Returns paginated list of fraud cases with filters',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function index(Request $request): JsonResponse
    {
        $request->validate(
            [
                'status'      => 'nullable|in:pending,investigating,confirmed,false_positive,resolved',
                'severity'    => 'nullable|in:low,medium,high,critical',
                'type'        => 'nullable|string|max:50',
                'assigned_to' => 'nullable|uuid',
                'date_from'   => 'nullable|date',
                'date_to'     => 'nullable|date|after_or_equal:date_from',
                'min_amount'  => 'nullable|numeric|min:0',
                'max_amount'  => 'nullable|numeric|min:0',
                'search'      => 'nullable|string|max:100',
                'sort_by'     => 'nullable|in:created_at,detected_at,severity,amount,risk_score',
                'sort_order'  => 'nullable|in:asc,desc',
                'per_page'    => 'nullable|integer|min:10|max:100',
            ]
        );

        $cases = $this->caseService->searchCases($request->all());

        return response()->json([
            'data' => $cases->items(),
            'meta' => [
                'total'        => $cases->total(),
                'per_page'     => $cases->perPage(),
                'current_page' => $cases->currentPage(),
                'last_page'    => $cases->lastPage(),
            ],
        ]);
    }

        #[OA\Get(
            path: '/api/fraud/cases/{caseId}',
            operationId: 'fraudCasesShow',
            tags: ['Fraud Cases'],
            summary: 'Get fraud case details',
            description: 'Returns detailed information about a fraud case',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'caseId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function show(string $caseId): JsonResponse
    {
        $case = FraudCase::query()->allTeams()->with('fraudScore')->findOrFail($caseId);

        // Get similar cases
        $similarCases = $this->caseService->similarCases($case);

        return response()->json(
            [
                'case'          => $case,
                'similar_cases' => $similarCases->map(
                    function ($similarCase) {
                        return [
                            'id'          => $similarCase->id,
                            'case_number' => $similarCase->case_number,
                            'severity'    => $similarCase->severity,
                            'status'      => $similarCase->status,
                            'created_at'  => $similarCase->created_at,
                        ];
                    }
                ),
            ]
        );
    }

        #[OA\Put(
            path: '/api/fraud/cases/{caseId}',
            operationId: 'fraudCasesUpdate',
            tags: ['Fraud Cases'],
            summary: 'Update fraud case',
            description: 'Updates a fraud case with new information',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'caseId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function update(Request $request, string $caseId): JsonResponse
    {
        $data = $request->validate(
            [
                'status'               => 'nullable|in:pending,investigating,confirmed,false_positive,resolved',
                'severity'             => 'nullable|in:low,medium,high,critical',
                'assigned_to'          => ['nullable', 'uuid', $this->complianceStaff('uuid')],
                'note'                 => 'nullable|string|max:1000',
                'note_type'            => 'nullable|in:investigation,analysis,action,resolution',
                'evidence'             => 'nullable|array',
                'evidence.type'        => 'required_with:evidence|string',
                'evidence.description' => 'required_with:evidence|string',
            ]
        );

        $case = FraudCase::query()->allTeams()->findOrFail($caseId);

        $updatedCase = $this->caseService->updateInvestigation($case, $data);

        return response()->json(
            [
                'message' => 'Fraud case updated successfully',
                'case'    => $updatedCase,
            ]
        );
    }

        #[OA\Post(
            path: '/api/fraud/cases/{caseId}/resolve',
            operationId: 'fraudCasesResolve',
            tags: ['Fraud Cases'],
            summary: 'Resolve fraud case',
            description: 'Resolves a fraud case with outcome',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'caseId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function resolve(Request $request, string $caseId): JsonResponse
    {
        $request->validate(
            [
                'resolution' => 'required|string|max:500',
                'outcome'    => 'required|in:fraud,legitimate,unknown',
            ]
        );

        $case = FraudCase::query()->allTeams()->findOrFail($caseId);

        $resolvedCase = $this->caseService->resolveCase(
            $case,
            $request->resolution,
            $request->outcome
        );

        return response()->json(
            [
                'message' => 'Fraud case resolved successfully',
                'case'    => $resolvedCase,
            ]
        );
    }

        #[OA\Post(
            path: '/api/fraud/cases/{caseId}/escalate',
            operationId: 'fraudCasesEscalate',
            tags: ['Fraud Cases'],
            summary: 'Escalate fraud case',
            description: 'Escalates a fraud case with reason',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'caseId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function escalate(Request $request, string $caseId): JsonResponse
    {
        $request->validate(
            [
                'reason' => 'required|string|max:500',
            ]
        );

        $case = FraudCase::query()->allTeams()->findOrFail($caseId);

        $escalatedCase = $this->caseService->escalateCase($case, $request->reason);

        return response()->json(
            [
                'message' => 'Fraud case escalated successfully',
                'case'    => $escalatedCase,
            ]
        );
    }

        #[OA\Get(
            path: '/api/fraud/cases/statistics',
            operationId: 'fraudCasesStatistics',
            tags: ['Fraud Cases'],
            summary: 'Get fraud case statistics',
            description: 'Returns fraud case statistics with optional date filters',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function statistics(Request $request): JsonResponse
    {
        $request->validate(
            [
                'date_from' => 'nullable|date',
                'date_to'   => 'nullable|date|after_or_equal:date_from',
            ]
        );

        $statistics = $this->caseService->getCaseStatistics($request->all());

        return response()->json(['statistics' => $statistics]);
    }

        #[OA\Post(
            path: '/api/fraud/cases/{caseId}/assign',
            operationId: 'fraudCasesAssign',
            tags: ['Fraud Cases'],
            summary: 'Assign case to investigator',
            description: 'Assigns a fraud case to an investigator',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'caseId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function assign(Request $request, string $caseId): JsonResponse
    {
        $request->validate(
            [
                'investigator_id' => ['required', 'integer', $this->complianceStaff('id')],
            ]
        );

        $case = FraudCase::query()->allTeams()->findOrFail($caseId);

        $investigator = User::query()->findOrFail($request->integer('investigator_id'));
        $case = $this->caseService->assignCase($case, $investigator);

        return response()->json(
            [
                'message' => 'Case assigned successfully',
                'case'    => $case,
            ]
        );
    }

        #[OA\Post(
            path: '/api/fraud/cases/{caseId}/evidence',
            operationId: 'fraudCasesAddEvidence',
            tags: ['Fraud Cases'],
            summary: 'Add evidence to case',
            description: 'Adds evidence to a fraud case',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'caseId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function addEvidence(Request $request, string $caseId): JsonResponse
    {
        $request->validate(
            [
                'type'        => 'required|in:document,screenshot,log,communication,other',
                'description' => 'required|string|max:500',
                'file'        => 'nullable|file|max:10240', // 10MB max
                'metadata'    => 'nullable|array',
            ]
        );

        $case = FraudCase::query()->allTeams()->findOrFail($caseId);

        $evidenceData = [
            'type'        => $request->type,
            'description' => $request->description,
            'metadata'    => $request->metadata ?? [],
        ];

        // Handle file upload
        if ($request->hasFile('file')) {
            $path = $request->file('file')->store('fraud-evidence', 'local');
            abort_if($path === false, 500, 'The evidence file could not be stored.');
            $evidenceData['file_path'] = $path;
            $evidenceData['file_name'] = mb_scrub($request->file('file')->getClientOriginalName());
        }

        $updatedCase = $this->caseService->updateInvestigation(
            $case,
            [
                'evidence' => $evidenceData,
            ]
        );

        return response()->json(
            [
                'message' => 'Evidence added successfully',
                'case'    => $updatedCase,
            ]
        );
    }

        #[OA\Get(
            path: '/api/fraud/cases/{caseId}/evidence/{evidence}/file',
            operationId: 'fraudCasesDownloadEvidence',
            tags: ['Fraud Cases'],
            summary: 'Download an evidence file',
            description: 'Returns the file of one piece of evidence. The number is its place in the evidence list of the case, counted from 0.',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'caseId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'evidence', in: 'path', required: true, schema: new OA\Schema(type: 'integer', minimum: 0)),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'The file'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    #[OA\Response(
        response: 404,
        description: 'No such case, no such evidence, or the evidence has no file'
    )]
    public function downloadEvidence(string $caseId, int $evidence): StreamedResponse
    {
        $case = FraudCase::query()->allTeams()->findOrFail($caseId);
        $path = $case->evidence[$evidence]['file_path'] ?? null;
        $disk = Storage::disk('local');

        // Only a file that addEvidence() stored, never another file of the disk.
        abort_unless(is_string($path) && preg_match('#^fraud-evidence/[A-Za-z0-9]+(\.[A-Za-z0-9]+)?$#D', $path) === 1 && $disk->exists($path), 404);

        AuditLog::log('fraud_case.evidence_downloaded', $case, null, null, ['evidence' => $evidence], 'fraud,evidence');

        // A browser that cannot read the name needs one with ASCII letters.
        $name = $case->evidence[$evidence]['file_name'] ?? null;
        $name = is_string($name) ? str_replace(['/', '\\'], '-', $name) : '';
        if (trim(str_replace('%', '', Str::ascii($name))) === '') {
            $name = basename($path);
        }

        return response()->streamDownload(
            function () use ($disk, $path): void {
                $stream = $disk->readStream($path);
                if (is_resource($stream)) {
                    fpassthru($stream);
                    fclose($stream);
                }
            },
            $name,
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

        #[OA\Get(
            path: '/api/fraud/cases/{caseId}/timeline',
            operationId: 'fraudCasesTimeline',
            tags: ['Fraud Cases'],
            summary: 'Get case timeline',
            description: 'Returns the investigation timeline for a fraud case',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'caseId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Successful operation'
    )]
    #[OA\Response(
        response: 500,
        description: 'Server error'
    )]
    #[OA\Response(
        response: 403,
        description: 'Compliance staff only (admin, super_admin, bank_admin, compliance_officer, risk_manager)'
    )]
    public function timeline(string $caseId): JsonResponse
    {
        $case = FraudCase::query()->allTeams()->findOrFail($caseId);

        $timeline = [];

        // Case created
        $timeline[] = [
            'timestamp'   => $case->created_at?->toIso8601String(),
            'type'        => 'case_created',
            'description' => 'Fraud case created',
            'actor'       => 'System',
        ];

        // Everything the service logged: notes, status changes, escalations, resolution.
        foreach ($case->actions_taken ?? [] as $action) {
            if (! is_array($action) || ($action['action'] ?? null) === 'created') {
                continue;
            }

            $timeline[] = [
                'timestamp'   => $action['timestamp'] ?? null,
                'type'        => $action['action'] ?? 'note',
                'description' => $action['note'] ?? $action['reason'] ?? (isset($action['to']) ? "Changed to {$action['to']}" : ($action['action'] ?? '')),
                'actor'       => $action['by'] ?? 'system',
            ];
        }

        // Sort by timestamp
        usort($timeline, fn ($a, $b) => $a['timestamp'] <=> $b['timestamp']);

        return response()->json(['timeline' => $timeline]);
    }

    /** The user must be able to open the case that is given to them. */
    private function complianceStaff(string $column): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($column): void {
            if (! StaffRoles::userHasAny(User::query()->where($column, $value)->first(), StaffRoles::COMPLIANCE)) {
                $fail('The investigator must be a member of the compliance staff.');
            }
        };
    }
}
