<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Fraud\Models\FraudCase;
use App\Domain\Fraud\Models\FraudRule;
use App\Domain\Fraud\Models\FraudScore;
use App\Domain\Fraud\Services\FraudCaseService;
use App\Domain\Fraud\Services\RuleEngineService;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
 * Compliance staff work the fraud rules, cases and scores. The role on the
 * route group decides who gets in; the endpoints behind it have to work.
 */

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    $this->officer = User::factory()->createOne(['name' => 'Officer']);
    $this->officer->assignRole('compliance_officer');
    Sanctum::actingAs($this->officer, ['read', 'write', 'delete']);
});

/**
 * @param  array<string, mixed>  $change
 * @return array<string, mixed>
 */
function amountRule(array $change = []): array
{
    return array_merge([
        'name'        => 'Large payment',
        'code'        => 'AMT-900',
        'description' => 'A payment over the limit',
        'category'    => 'amount',
        'severity'    => 'high',
        'conditions'  => [],
        'thresholds'  => ['max_amount' => 1000],
        'actions'     => ['flag'],
        'base_score'  => 50,
    ], $change);
}

describe('rules', function (): void {
    it('creates, shows, changes, switches and deletes a rule', function (): void {
        $id = $this->postJson('/api/fraud/rules', amountRule())->assertCreated()->assertJsonPath('rule.is_active', true)->json('rule.id');

        $this->getJson("/api/fraud/rules/{$id}")->assertOk()
            ->assertJsonPath('rule.code', 'AMT-900')
            ->assertJsonPath('performance.triggers_count', 0);
        $this->putJson("/api/fraud/rules/{$id}", ['name' => 'Large payment', 'base_score' => 70])->assertOk()->assertJsonPath('rule.base_score', 70);
        $this->postJson("/api/fraud/rules/{$id}/toggle")->assertOk()->assertJsonPath('rule.is_active', false);
        $this->deleteJson("/api/fraud/rules/{$id}")->assertOk();
        $this->getJson("/api/fraud/rules/{$id}")->assertNotFound();
    });

    it('does not let a request write the counters of a rule', function (): void {
        $this->postJson('/api/fraud/rules', amountRule(['triggers_count' => 99, 'true_positives' => 99]))->assertCreated();

        expect(FraudRule::query()->where('code', 'AMT-900')->firstOrFail()->only(['triggers_count', 'true_positives']))->toBe(['triggers_count' => 0, 'true_positives' => 0]);
    });

    it('refuses to empty a field that every rule must have', function (): void {
        $rule = FraudRule::query()->create(amountRule());

        $this->putJson("/api/fraud/rules/{$rule->id}", ['description' => null])->assertUnprocessable()->assertJsonValidationErrors('description');
    });

    it('answers 404 for an id that is not a rule id', function (): void {
        $this->getJson('/api/fraud/rules/not-an-id')->assertNotFound();
    });

    it('tests a rule the way a real payment would be checked', function (): void {
        $rule = FraudRule::query()->create(amountRule(['is_active' => false]));

        $this->postJson("/api/fraud/rules/{$rule->id}/test", ['context' => ['amount' => 1500]])->assertOk()->assertJsonPath('triggered', true)->assertJsonPath('score', 75);
        $this->postJson("/api/fraud/rules/{$rule->id}/test", ['context' => ['amount' => 500]])->assertOk()->assertJsonPath('triggered', false)->assertJsonPath('score', 0);
        expect($rule->refresh()->triggers_count)->toBe(0);
    });

    it('tests every default rule without an error', function (): void {
        $this->postJson('/api/fraud/rules/create-defaults')->assertOk()->assertJsonPath('rules_created', 5);
        $this->postJson('/api/fraud/rules/create-defaults')->assertOk()->assertJsonPath('rules_created', 0);

        foreach (FraudRule::query()->get() as $rule) {
            $this->postJson("/api/fraud/rules/{$rule->id}/test", ['context' => ['amount' => 10]])->assertOk()->assertJsonPath('triggered', false);
        }
    });

    it('refuses test data that a rule cannot read', function (): void {
        $rule = FraudRule::query()->create(amountRule(['category' => 'geography', 'conditions' => ['check_impossible_travel' => true]]));
        $context = ['ip_country' => 'LT', 'timestamp' => '2026-12-22T10:00:00Z', 'last_location' => ['country' => 'US', 'timestamp' => '2026-12-22T09:30:00Z']];

        $this->postJson("/api/fraud/rules/{$rule->id}/test", ['context' => $context])->assertOk()->assertJsonPath('triggered', true);
        $context['timestamp'] = 'not a time';
        $this->postJson("/api/fraud/rules/{$rule->id}/test", ['context' => $context])->assertUnprocessable()->assertJsonValidationErrors('context');
    });

    it('refuses a rule that the check could not read', function (array $change, string $field): void {
        $this->postJson('/api/fraud/rules', amountRule($change))->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->postJson('/api/fraud/rules/import', ['rules' => [amountRule($change)]])->assertUnprocessable()->assertJsonValidationErrors("rules.0.{$field}");
    })->with([
        'countries as text' => [['category' => 'geography', 'conditions' => ['high_risk_countries' => 'NG']], 'conditions'],
        'a limit in words'  => [['thresholds' => ['max_amount' => 'a lot']], 'thresholds.max_amount'],
    ]);

    it('finds a rule by a word in any letter case, the most severe first', function (): void {
        foreach (['low', 'critical', 'medium', 'high'] as $severity) {
            FraudRule::query()->create(amountRule(['name' => "Large {$severity}", 'code' => $severity, 'severity' => $severity]));
        }

        expect(array_column($this->getJson('/api/fraud/rules?search=large')->assertOk()->json('data'), 'severity'))->toBe(['critical', 'high', 'medium', 'low']);
    });

    it('does not break on a device id that is not an id', function (): void {
        $rule = FraudRule::query()->create(amountRule(['category' => 'device', 'conditions' => ['require_trusted_device' => true]]));

        $this->postJson("/api/fraud/rules/{$rule->id}/test", ['context' => ['device_data' => ['fingerprint_id' => 'abc']]])->assertOk()->assertJsonPath('triggered', true);
    });

    it('imports what it exports', function (): void {
        app(RuleEngineService::class)->createDefaultRules();
        $exported = $this->getJson('/api/fraud/rules/export/all')->assertOk()->assertJsonPath('total_rules', 5)->json('rules');
        FraudRule::query()->delete();

        $this->postJson('/api/fraud/rules/import', ['rules' => $exported])->assertOk()->assertJsonPath('imported', 5)->assertJsonPath('skipped', 0);
        $this->postJson('/api/fraud/rules/import', ['rules' => $exported])->assertOk()->assertJsonPath('imported', 0)->assertJsonPath('skipped', 5);

        expect(FraudRule::query()->where('name', 'Large Transaction Amount')->firstOrFail()->thresholds)->toBe(['max_amount' => 25000]);
    });

    it('creates the default rules again after one of them was deleted', function (): void {
        FraudRule::query()->create(amountRule(['code' => 'AMT-002']));

        $this->postJson('/api/fraud/rules/create-defaults')->assertOk()->assertJsonPath('rules_created', 5);
    });

    it('counts the rules of the asked period', function (): void {
        FraudRule::query()->create(amountRule());
        FraudRule::query()->create(amountRule(['name' => 'Old', 'code' => 'AMT-901']))->forceFill(['created_at' => now()->subYear()])->save();

        $this->getJson('/api/fraud/rules/statistics')->assertOk()->assertJsonPath('statistics.total_rules', 2);
        $this->getJson('/api/fraud/rules/statistics?date_from=' . now()->toDateString() . '&date_to=' . now()->toDateString())->assertOk()->assertJsonPath('statistics.total_rules', 1);
    });
});

describe('scores', function (): void {
    it('shows a score and its case', function (): void {
        $score = FraudScore::factory()->create();
        $case = FraudCase::factory()->create(['fraud_score_id' => $score->id]);

        $this->getJson("/api/fraud/detection/score/{$score->id}")->assertOk()
            ->assertJsonPath('has_case', true)
            ->assertJsonPath('case_number', $case->case_number);
        $this->getJson('/api/fraud/detection/score/not-an-id')->assertNotFound();
    });

    it('keeps who decided the outcome, and counts it once for the rule', function (): void {
        $rule = FraudRule::query()->create(amountRule());
        $score = FraudScore::factory()->create(['triggered_rules' => ['AMT-900'], 'outcome' => null]);
        $decide = fn (string $outcome) => $this->putJson("/api/fraud/detection/score/{$score->id}/outcome", ['outcome' => $outcome, 'notes' => 'Called the customer'])->assertOk();
        $counts = fn (): array => array_values($rule->refresh()->only(['true_positives', 'false_positives', 'triggers_count']));

        $decide('unknown');
        expect($counts())->toBe([0, 0, 0]);
        $decide('fraud');
        $decide('fraud');
        expect($counts())->toBe([1, 0, 0]);
        $decide('legitimate');
        expect($counts())->toBe([0, 1, 0])
            ->and($score->refresh()->only(['outcome', 'outcome_notes']))->toBe(['outcome' => 'legitimate', 'outcome_notes' => 'Called the customer'])
            ->and((int) $score->confirmed_by)->toBe($this->officer->id)
            ->and($score->outcome_confirmed_at)->not->toBeNull()
            ->and((float) $rule->precision_rate)->toBe(0.0);

        // The rule was replaced, so its counters know nothing of the decision.
        $rule->update(['false_positives' => 0]);
        $decide('unknown');
        expect($counts())->toBe([0, 0, 0])->and($rule->precision_rate)->toBeNull();
    });
});

describe('cases', function (): void {
    it('lists and shows the real cases, and looking at one changes nothing', function (): void {
        $account = Account::factory()->create();
        $case = FraudCase::factory()->create(['subject_account_uuid' => $account->uuid, 'severity' => 'high', 'actions_taken' => []]);
        $similar = FraudCase::factory()->create(['subject_account_uuid' => $account->uuid, 'severity' => 'low']);

        $this->getJson('/api/fraud/cases?severity=high')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $case->id);
        $this->getJson("/api/fraud/cases/{$case->id}")->assertOk()
            ->assertJsonPath('case.case_number', $case->case_number)
            ->assertJsonPath('similar_cases.0.id', $similar->id);
        expect($case->refresh()->actions_taken)->toBe([]);
        $this->getJson('/api/fraud/cases?sort_by=severity&sort_order=desc')->assertOk()->assertJsonPath('data.0.severity', 'high');
        $this->getJson('/api/fraud/cases/case-456')->assertNotFound();
        $this->getJson('/api/fraud/cases/statistics')->assertOk()->assertJsonPath('statistics.total_cases', 2);
    });

    it('works a case from the assignment to the decision', function (): void {
        $score = FraudScore::factory()->create(['outcome' => null, 'triggered_rules' => []]);
        $case = FraudCase::factory()->create(['status' => 'pending', 'severity' => 'medium', 'actions_taken' => [], 'fraud_score_id' => $score->id]);

        $this->postJson("/api/fraud/cases/{$case->id}/assign", ['investigator_id' => $this->officer->id])->assertOk()
            ->assertJsonPath('case.assigned_to', $this->officer->uuid)
            ->assertJsonPath('case.status', 'investigating');
        $this->putJson("/api/fraud/cases/{$case->id}", ['note' => 'Asked for the invoice'])->assertOk();
        $this->postJson("/api/fraud/cases/{$case->id}/escalate", ['reason' => 'Second report'])->assertOk()->assertJsonPath('case.severity', 'high');
        $this->postJson("/api/fraud/cases/{$case->id}/resolve", ['resolution' => 'Confirmed by the bank', 'outcome' => 'fraud'])->assertOk()->assertJsonPath('case.status', 'confirmed');

        expect(array_column($this->getJson("/api/fraud/cases/{$case->id}/timeline")->assertOk()->json('timeline'), 'type'))
            ->toBe(['case_created', 'assigned', 'note', 'escalated', 'resolved', 'owner_risk_raised'])
            ->and($score->refresh()->outcome)->toBe('fraud')
            ->and((int) $score->confirmed_by)->toBe($this->officer->id);
    });

    it('assigns a case only to compliance staff', function (): void {
        $case = FraudCase::factory()->create(['assigned_to' => null]);

        $this->postJson("/api/fraud/cases/{$case->id}/assign", ['investigator_id' => User::factory()->createOne()->id])
            ->assertUnprocessable()->assertJsonValidationErrors('investigator_id');
        $this->putJson("/api/fraud/cases/{$case->id}", ['assigned_to' => User::factory()->createOne()->uuid])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->postJson("/api/fraud/cases/{$case->id}/assign", ['investigator_id' => 'abc'])->assertUnprocessable();
        $this->putJson("/api/fraud/cases/{$case->id}", ['assigned_to' => 'abc'])->assertUnprocessable();
        expect($case->refresh()->assigned_to)->toBeNull();
    });

    it('writes a changed severity and investigator into the timeline', function (): void {
        $case = FraudCase::factory()->create(['severity' => 'critical', 'assigned_to' => null, 'actions_taken' => []]);

        $this->putJson("/api/fraud/cases/{$case->id}", ['severity' => 'low', 'assigned_to' => $this->officer->uuid])->assertOk();

        expect(array_column($this->getJson("/api/fraud/cases/{$case->id}/timeline")->json('timeline'), 'description'))
            ->toBe(['Fraud case created', 'Changed to low', 'Assigned to Officer']);
    });

    it('says so when an evidence file could not be stored', function (): void {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->andReturn(false);
        Storage::set('local', $disk);
        $case = FraudCase::factory()->create(['evidence' => []]);

        $this->post("/api/fraud/cases/{$case->id}/evidence", [
            'type' => 'document', 'description' => 'Invoice', 'file' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(500);
        expect($case->refresh()->evidence)->toBe([]);
    });

    it('stores an evidence file where the web cannot reach it', function (): void {
        Storage::fake('local');
        $case = FraudCase::factory()->create(['evidence' => []]);

        $this->post("/api/fraud/cases/{$case->id}/evidence", [
            'type' => 'document', 'description' => 'Invoice', 'file' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();

        $evidence = $case->refresh()->evidence[0];
        expect($evidence['added_by'])->toBe('Officer');
        Storage::disk('local')->assertExists($evidence['file_path']);
    });

    it('shows staff the cases of every team, and numbers a new case after all of them', function (): void {
        $account = Account::factory()->create();
        $number = 'FC-' . now()->format('Ym') . '-000007';
        $case = FraudCase::factory()->create(['case_number' => $number, 'subject_account_uuid' => $account->uuid]);
        FraudCase::factory()->create(['subject_account_uuid' => $account->uuid]);
        $score = FraudScore::factory()->create();
        FraudCase::query()->whereKey($case->id)->update(['fraud_score_id' => $score->id]);
        $scope = FraudCase::query()->getModel()->getGlobalScope('team');
        // The scope is switched off in tests. This one hides every case, as
        // the real one hides the cases of the other teams.
        FraudCase::addGlobalScope('team', fn (Builder $query) => $query->whereRaw('1 = 0'));

        try {
            $this->getJson('/api/fraud/cases')->assertOk()->assertJsonPath('meta.total', 2);
            $this->getJson("/api/fraud/cases/{$case->id}")->assertOk()->assertJsonCount(1, 'similar_cases');
            $this->getJson("/api/fraud/cases/{$case->id}/timeline")->assertOk();
            $this->getJson('/api/fraud/cases/statistics')->assertOk()->assertJsonPath('statistics.total_cases', 2);
            $this->getJson("/api/fraud/detection/score/{$score->id}")->assertOk()->assertJsonPath('has_case', true);
            $new = app(FraudCaseService::class)->createFromFraudScore(FraudScore::factory()->create());
        } finally {
            FraudCase::addGlobalScope('team', $scope);
        }

        expect($new->case_number)->toBe('FC-' . now()->format('Ym') . '-000008');
    });
});

describe('audit log of the rules', function (): void {
    it('records who changed a rule and what the rule was before', function (): void {
        $id = $this->postJson('/api/fraud/rules', amountRule())->assertCreated()->json('rule.id');
        $this->putJson("/api/fraud/rules/{$id}", ['thresholds' => ['max_amount' => 5000], 'base_score' => 50])->assertOk();
        $this->postJson("/api/fraud/rules/{$id}/toggle")->assertOk();
        $this->deleteJson("/api/fraud/rules/{$id}")->assertOk();

        $log = AuditLog::query()->where('auditable_type', FraudRule::class)->where('auditable_id', $id)->orderBy('id')->get();

        expect($log->pluck('action')->all())->toBe(['fraud_rule.created', 'fraud_rule.updated', 'fraud_rule.updated', 'fraud_rule.deleted'])
            ->and($log->pluck('user_uuid')->unique()->all())->toBe([$this->officer->uuid])
            ->and($log[0]->old_values)->toBeNull()
            ->and($log[0]->new_values['code'] ?? null)->toBe('AMT-900')
            ->and($log[0]->new_values['is_active'] ?? null)->toBeTrue()
            ->and($log[0]->new_values['weight'] ?? null)->toBe('1.00')
            ->and($log[1]->old_values)->toEqual(['thresholds' => ['max_amount' => 1000]])
            ->and($log[1]->new_values)->toEqual(['thresholds' => ['max_amount' => 5000]])
            ->and($log[2]->old_values)->toBe(['is_active' => true])
            ->and($log[2]->new_values)->toBe(['is_active' => false])
            ->and($log[3]->old_values['thresholds'] ?? null)->toEqual(['max_amount' => 5000])
            ->and($log[3]->new_values)->toBeNull();
    });

    it('records imported and default rules', function (): void {
        $this->postJson('/api/fraud/rules/import', ['rules' => [amountRule()]])->assertOk();
        $this->postJson('/api/fraud/rules/create-defaults')->assertOk();

        expect(AuditLog::query()->where('action', 'fraud_rule.created')->count())->toBe(FraudRule::query()->count())
            ->and(FraudRule::query()->count())->toBeGreaterThan(1);
    });

    it('does not record a rule that fires', function (): void {
        $rule = FraudRule::query()->create(amountRule());

        $rule->recordTrigger();

        expect($rule->refresh()->triggers_count)->toBe(1)
            ->and(AuditLog::query()->where('action', 'fraud_rule.updated')->count())->toBe(0);
    });

    it('does not change a rule when the change cannot be recorded', function (): void {
        $rule = FraudRule::query()->create(amountRule());
        AuditLog::creating(fn () => throw new RuntimeException('no audit log'));

        $this->postJson('/api/fraud/rules', amountRule(['name' => 'Other', 'code' => 'AMT-901']))->assertServerError();
        $this->putJson("/api/fraud/rules/{$rule->id}", ['base_score' => 1])->assertServerError();
        $this->postJson("/api/fraud/rules/{$rule->id}/toggle")->assertServerError();
        $this->deleteJson("/api/fraud/rules/{$rule->id}")->assertServerError();

        $rules = FraudRule::query()->get();
        expect($rules)->toHaveCount(1)
            ->and($rules[0]->base_score)->toBe(50)
            ->and($rules[0]->is_active)->toBeTrue();
    });
});

describe('evidence files', function (): void {
    beforeEach(function (): void {
        Storage::fake('local');
        $this->case = FraudCase::factory()->create(['evidence' => null]);
        $this->file = "/api/fraud/cases/{$this->case->id}/evidence";
    });

    it('gives back the uploaded file under its own name', function (): void {
        $this->postJson($this->file, ['type' => 'log', 'description' => 'A note without a file'])->assertOk();
        $this->post($this->file, [
            'type'        => 'document',
            'description' => 'Statement of the bank',
            'file'        => UploadedFile::fake()->createWithContent('Išrašas 12.pdf', 'the statement'),
        ])->assertOk();

        $response = $this->get("{$this->file}/1/file")->assertOk()->assertDownload();

        expect($response->streamedContent())->toBe('the statement')
            ->and($response->headers->get('Content-Disposition'))->toContain("filename*=utf-8''I%C5%A1ra%C5%A1as%2012.pdf")
            ->and($response->headers->get('Content-Type'))->toBe('application/octet-stream')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');

        $log = AuditLog::query()->where('action', 'fraud_case.evidence_downloaded')->sole();
        expect($log->user_uuid)->toBe($this->officer->uuid)
            ->and($log->auditable_id)->toBe((string) $this->case->id)
            ->and($log->metadata)->toBe(['evidence' => 1]);
    });

    it('takes and gives back a file with an unusual name', function (string $name, string $shown): void {
        $this->post($this->file, [
            'type'        => 'document',
            'description' => 'Contract',
            'file'        => UploadedFile::fake()->createWithContent($name, 'the contract'),
        ])->assertOk();

        $response = $this->get("{$this->file}/0/file")->assertOk();

        expect($response->streamedContent())->toBe('the contract')
            ->and(rawurldecode((string) $response->headers->get('Content-Disposition')))->toContain($shown);
    })->with([
        'no letter in ASCII' => ["\u{5408}\u{540C}", 'filename'],
        'another encoding'   => ["I\xF0ra\xF0as.pdf", 'I?ra?as.pdf'],
        'folders'            => ['..\\..\\contract.pdf', 'contract.pdf'],
    ]);

    it('gives back a file that was uploaded before its name was kept', function (): void {
        Storage::disk('local')->put('fraud-evidence/abc123.txt', 'old');
        $this->case->update(['evidence' => [['type' => 'log', 'file_path' => 'fraud-evidence/abc123.txt']]]);

        $this->get("{$this->file}/0/file")->assertOk()->assertDownload('abc123.txt');
    });

    it('finds nothing where there is no file', function (array $evidence, string $index): void {
        Storage::disk('local')->put('secret.txt', 'not evidence');
        $this->case->update(['evidence' => $evidence]);

        $this->getJson("{$this->file}/{$index}/file")->assertNotFound();
        expect(AuditLog::query()->where('action', 'fraud_case.evidence_downloaded')->exists())->toBeFalse();
    })->with([
        'no such entry'            => [[['type' => 'log']], '7'],
        'an entry without a file'  => [[['type' => 'log']], '0'],
        'a file that is gone'      => [[['file_path' => 'fraud-evidence/gone.txt']], '0'],
        'a file of something else' => [[['file_path' => 'secret.txt']], '0'],
        'a way out of the folder'  => [[['file_path' => 'fraud-evidence/../secret.txt']], '0'],
        'a very large number'      => [[['type' => 'log']], '99999999999999999999'],
        'not a number'             => [[['type' => 'log']], 'first'],
    ]);
});

it('refuses every endpoint to a customer', function (string $method, string $path): void {
    Sanctum::actingAs(User::factory()->createOne(), ['read', 'write', 'delete']);
    $path = str_replace(['{case}', '{score}', '{rule}'], [
        (string) FraudCase::factory()->create()->id,
        (string) FraudScore::factory()->create()->id,
        (string) FraudRule::query()->create(amountRule())->id,
    ], $path);

    $this->json($method, "/api/fraud/{$path}")->assertForbidden();
})->with([
    ['GET', 'cases'], ['GET', 'cases/statistics'], ['GET', 'cases/{case}'], ['PUT', 'cases/{case}'],
    ['POST', 'cases/{case}/resolve'], ['POST', 'cases/{case}/escalate'], ['POST', 'cases/{case}/assign'],
    ['POST', 'cases/{case}/evidence'], ['GET', 'cases/{case}/evidence/0/file'], ['GET', 'cases/{case}/timeline'],
    ['GET', 'detection/score/{score}'], ['PUT', 'detection/score/{score}/outcome'],
    ['POST', 'rules'], ['PUT', 'rules/{rule}'], ['DELETE', 'rules/{rule}'], ['POST', 'rules/{rule}/toggle'],
    ['POST', 'rules/{rule}/test'], ['POST', 'rules/create-defaults'], ['GET', 'rules/export/all'], ['POST', 'rules/import'],
]);
