<?php

namespace App\Http\Controllers\API\Fraud;

use App\Domain\Fraud\Models\FraudRule;
use App\Domain\Fraud\Services\RuleEngineService;
use App\Http\Controllers\Controller;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use ErrorException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use TypeError;

#[OA\Tag(
    name: 'Fraud Rules',
    description: 'Fraud rule management, testing, import/export'
)]
class FraudRuleController extends Controller
{
    public function __construct(
        private readonly RuleEngineService $ruleEngine,
    ) {
    }

    /**
     * What a request may write to a rule, apart from its name and code. The
     * counters are ours. A rule may have no conditions, only thresholds.
     *
     * @return array<string, string|list<string|Closure>>
     */
    private function fields(string $required, string $present): array
    {
        return [
            'description' => "{$required}|string",
            'category'    => "{$required}|in:velocity,pattern,amount,geography,device,behavior",
            'severity'    => "{$required}|in:low,medium,high,critical",
            'conditions'  => [
                ...explode('|', $present),
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    foreach (['high_risk_countries', 'behavioral_patterns'] as $key) {
                        if (is_array($value) && isset($value[$key]) && ! is_array($value[$key])) {
                            $fail("The {$key} condition must be a list.");
                        }
                    }
                },
            ],
            'thresholds'   => 'nullable|array',
            'thresholds.*' => 'numeric',
            'time_window'  => 'nullable|in:1h,24h,7d,30d',
            'actions'      => "{$required}|array",
            'actions.*'    => 'in:block,flag,review,notify,challenge',
            'base_score'   => "{$required}|integer|min:0|max:100",
            'weight'       => 'sometimes|required|numeric|min:0|max:10',
            'is_blocking'  => 'sometimes|required|boolean',
            'is_active'    => 'sometimes|required|boolean',
        ];
    }

        #[OA\Get(
            path: '/api/fraud/rules',
            operationId: 'fraudRulesIndex',
            tags: ['Fraud Rules'],
            summary: 'List fraud rules',
            description: 'Returns paginated list of fraud rules with filters',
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
                'category'    => 'nullable|in:velocity,pattern,amount,geography,device,behavior',
                'severity'    => 'nullable|in:low,medium,high,critical',
                'is_active'   => 'nullable|boolean',
                'is_blocking' => 'nullable|boolean',
                'search'      => 'nullable|string|max:100',
            ]
        );

        $query = FraudRule::query();

        if ($request->has('category')) {
            $query->where('category', $request->category);
        }

        if ($request->has('severity')) {
            $query->where('severity', $request->severity);
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->has('is_blocking')) {
            $query->where('is_blocking', $request->boolean('is_blocking'));
        }

        if ($request->search) {
            $searchTerm = $request->search;
            $query->where(
                function ($q) use ($searchTerm) {
                    $q->whereLike('name', "%{$searchTerm}%")
                        ->orWhereLike('code', "%{$searchTerm}%")
                        ->orWhereLike('description', "%{$searchTerm}%");
                }
            );
        }

        $rules = $query->orderByRaw(FraudRule::SEVERITY_RANK . ' desc')
            ->orderBy('base_score', 'desc')
            ->paginate($request->per_page ?? 20);

        return response()->json($rules);
    }

        #[OA\Get(
            path: '/api/fraud/rules/{rule}',
            operationId: 'fraudRulesShow',
            tags: ['Fraud Rules'],
            summary: 'Get fraud rule details',
            description: 'Returns detailed information about a fraud rule',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'rule', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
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
    public function show(string $ruleId): JsonResponse
    {
        $rule = FraudRule::findOrFail($ruleId);

        return response()->json(
            [
                'rule'        => $rule,
                'performance' => $rule->getPerformanceMetrics(),
            ]
        );
    }

        #[OA\Post(
            path: '/api/fraud/rules',
            operationId: 'fraudRulesStore',
            tags: ['Fraud Rules'],
            summary: 'Create fraud rule',
            description: 'Creates a new fraud detection rule',
            security: [['sanctum' => []]]
        )]
    #[OA\Response(
        response: 201,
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
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:fraud_rules',
            'code' => 'required|string|max:50|unique:fraud_rules',
            ...$this->fields('required', 'present'),
        ]);

        $rule = FraudRule::create($data)->refresh();

        // Clear rules cache
        Cache::forget('active_fraud_rules');

        return response()->json(
            [
                'message' => 'Fraud rule created successfully',
                'rule'    => $rule,
            ],
            201
        );
    }

        #[OA\Put(
            path: '/api/fraud/rules/{rule}',
            operationId: 'fraudRulesUpdate',
            tags: ['Fraud Rules'],
            summary: 'Update fraud rule',
            description: 'Updates an existing fraud detection rule',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'rule', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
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
    public function update(Request $request, string $ruleId): JsonResponse
    {
        $rule = FraudRule::findOrFail($ruleId);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('fraud_rules')->ignore($rule->id)],
            ...$this->fields('sometimes|required', 'sometimes|present'),
        ]);

        $rule->update($data);

        // Clear rules cache
        Cache::forget('active_fraud_rules');

        return response()->json(
            [
                'message' => 'Fraud rule updated successfully',
                'rule'    => $rule,
            ]
        );
    }

        #[OA\Delete(
            path: '/api/fraud/rules/{rule}',
            operationId: 'fraudRulesDestroy',
            tags: ['Fraud Rules'],
            summary: 'Delete fraud rule',
            description: 'Deletes a fraud detection rule',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'rule', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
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
    public function destroy(string $ruleId): JsonResponse
    {
        $rule = FraudRule::findOrFail($ruleId);

        $rule->delete();

        // Clear rules cache
        Cache::forget('active_fraud_rules');

        return response()->json(
            [
                'message' => 'Fraud rule deleted successfully',
            ]
        );
    }

        #[OA\Post(
            path: '/api/fraud/rules/{rule}/toggle',
            operationId: 'fraudRulesToggleStatus',
            tags: ['Fraud Rules'],
            summary: 'Toggle rule status',
            description: 'Toggles the active status of a fraud rule',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'rule', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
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
    public function toggleStatus(string $ruleId): JsonResponse
    {
        $rule = FraudRule::findOrFail($ruleId);

        $rule->update(['is_active' => ! $rule->is_active]);

        // Clear rules cache
        Cache::forget('active_fraud_rules');

        return response()->json(
            [
                'message' => 'Rule status toggled successfully',
                'rule'    => $rule,
            ]
        );
    }

        #[OA\Post(
            path: '/api/fraud/rules/{rule}/test',
            operationId: 'fraudRulesTest',
            tags: ['Fraud Rules'],
            summary: 'Test fraud rule',
            description: 'Tests a fraud rule against provided context',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'rule', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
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
    public function test(Request $request, string $ruleId): JsonResponse
    {
        $request->validate(
            [
                'context' => 'required|array',
            ]
        );

        $rule = FraudRule::findOrFail($ruleId);

        /** @var array<string, mixed> $context */
        $context = $request->input('context');

        try {
            $triggered = $this->ruleEngine->evaluateRule($rule, $context);
        } catch (TypeError | ErrorException | InvalidFormatException) {
            throw ValidationException::withMessages(['context' => 'The rule cannot read a value in this context.']);
        }

        $score = $triggered ? $rule->calculateScore($context) : 0;

        return response()->json(
            [
                'triggered' => $triggered,
                'score'     => $score,
                'rule'      => [
                    'id'       => $rule->id,
                    'name'     => $rule->name,
                    'code'     => $rule->code,
                    'category' => $rule->category,
                    'severity' => $rule->severity,
                ],
            ]
        );
    }

        #[OA\Get(
            path: '/api/fraud/rules/statistics',
            operationId: 'fraudRulesStatistics',
            tags: ['Fraud Rules'],
            summary: 'Get rule statistics',
            description: 'Returns fraud rule statistics',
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

        $query = FraudRule::query();

        if ($request->date_from) {
            $query->where('created_at', '>=', $request->date_from);
        }

        if ($request->date_to) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $count = fn (string $column) => (clone $query)->groupBy($column)->selectRaw("{$column}, COUNT(*) as count")->pluck('count', $column);
        $mostTriggered = (clone $query)->orderByDesc('triggers_count')->take(10);

        $statistics = [
            'total_rules'        => (clone $query)->count(),
            'active_rules'       => (clone $query)->where('is_active', true)->count(),
            'blocking_rules'     => (clone $query)->where('is_blocking', true)->count(),
            'by_category'        => $count('category'),
            'by_severity'        => $count('severity'),
            'recently_triggered' => (clone $query)->where('last_triggered_at', '>=', now()->subDays(7))->count(),
            'never_triggered'    => (clone $query)->whereNull('last_triggered_at')->count(),
            'most_triggered'     => $mostTriggered->get(['id', 'name', 'code', 'triggers_count', 'last_triggered_at']),
        ];

        return response()->json(['statistics' => $statistics]);
    }

        #[OA\Post(
            path: '/api/fraud/rules/create-defaults',
            operationId: 'fraudRulesCreateDefaults',
            tags: ['Fraud Rules'],
            summary: 'Create default rules',
            description: 'Creates default fraud detection rules',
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
    public function createDefaults(): JsonResponse
    {

        $created = $this->ruleEngine->createDefaultRules();

        // Clear rules cache
        Cache::forget('active_fraud_rules');

        return response()->json(
            [
                'message'       => 'Default fraud rules created successfully',
                'rules_created' => $created,
            ]
        );
    }

        #[OA\Get(
            path: '/api/fraud/rules/export/all',
            operationId: 'fraudRulesExport',
            tags: ['Fraud Rules'],
            summary: 'Export rules',
            description: 'Exports all fraud rules as JSON',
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
    public function export(): JsonResponse
    {

        $rules = FraudRule::all()->map(
            function ($rule) {
                return [
                    'name'        => $rule->name,
                    'code'        => $rule->code,
                    'description' => $rule->description,
                    'category'    => $rule->category,
                    'severity'    => $rule->severity,
                    'conditions'  => $rule->conditions,
                    'thresholds'  => $rule->thresholds,
                    'actions'     => $rule->actions,
                    'base_score'  => $rule->base_score,
                    'time_window' => $rule->time_window,
                    'weight'      => $rule->weight,
                    'is_blocking' => $rule->is_blocking,
                    'is_active'   => $rule->is_active,
                ];
            }
        );

        return response()->json(
            [
                'rules'       => $rules,
                'exported_at' => now()->toIso8601String(),
                'total_rules' => $rules->count(),
            ]
        );
    }

        #[OA\Post(
            path: '/api/fraud/rules/import',
            operationId: 'fraudRulesImport',
            tags: ['Fraud Rules'],
            summary: 'Import rules',
            description: 'Imports fraud rules from JSON',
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
    public function import(Request $request): JsonResponse
    {
        $fields = $this->fields('required', 'present');
        $data = $request->validate([
            'rules'        => 'required|array',
            'rules.*.name' => 'required|string|max:255',
            'rules.*.code' => 'required|string|max:50',
            ...array_combine(array_map(fn (string $field): string => "rules.*.{$field}", array_keys($fields)), $fields),
        ]);

        $imported = 0;
        $skipped = 0;

        foreach ($data['rules'] as $ruleData) {
            // Skip if rule with same code exists
            if (FraudRule::where('code', $ruleData['code'])->exists()) {
                $skipped++;

                continue;
            }

            FraudRule::create($ruleData);
            $imported++;
        }

        // Clear rules cache
        Cache::forget('active_fraud_rules');

        return response()->json(
            [
                'message'  => 'Rules imported successfully',
                'imported' => $imported,
                'skipped'  => $skipped,
            ]
        );
    }
}
