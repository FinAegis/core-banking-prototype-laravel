<?php

/**
 * A caught database error breaks the whole open transaction on PostgreSQL,
 * unless the statement ran in a savepoint. This test finds the places where
 * the code catches such an error without one.
 */

declare(strict_types=1);

use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

/** Places that need no savepoint, each with its reason. */
const CAUGHT_WITHOUT_SAVEPOINT = [
    'app/Domain/Account/Ledger/LedgerPostingService.php::book'                   => 'The error is always thrown again, so nothing runs after it.',
    'app/Domain/MachinePay/Services/MppSettlementService.php::settle'            => 'settleOnce() is one transaction, so inside another one it is a savepoint.',
    'app/Domain/MachinePay/Services/MppSettlementService.php::settleOnce'        => 'The catch always throws, so the transaction ends.',
    'app/Domain/VirtualsAgent/Services/AgentOnboardingService.php::onboardAgent' => 'createAgent() is one transaction, so inside another one it is a savepoint.',
];

/**
 * @return list<string> "method:line" of every catch without a savepoint
 */
function catchesWithoutSavepoint(string $code): array
{
    $errors = ['UniqueConstraintViolationException', 'QueryException', 'PDOException', 'DeadlockException'];
    $savepoints = ['transaction', 'firstOrCreate', 'updateOrCreate', 'createOrFirst'];

    $finder = new NodeFinder();
    $found = [];
    $tree = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];

    foreach ($finder->findInstanceOf($tree, Node\Stmt\ClassMethod::class) as $method) {
        foreach ($finder->findInstanceOf([$method], Node\Stmt\TryCatch::class) as $try) {
            $isSafe = $finder->findFirst($try->stmts, function (Node $node) use ($savepoints): bool {
                if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
                    $call = $node->class->getLast() . '::' . $node->name->toString();
                    // SepaPayment::open() opens a transaction of its own.
                    if (in_array($call, ['Savepoint::run', 'Savepoint::forModel', 'SepaPayment::open'], true)) {
                        return true;
                    }
                }

                return ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall)
                    && $node->name instanceof Node\Identifier
                    && in_array($node->name->toString(), $savepoints, true);
            }) !== null;

            foreach ($isSafe ? [] : $try->catches as $catch) {
                foreach ($catch->types as $type) {
                    if (in_array($type->getLast(), $errors, true)) {
                        $found[] = $method->name->toString() . ':' . $catch->getStartLine();
                    }
                }
            }
        }
    }

    return $found;
}

it('runs every statement whose database error is caught in a savepoint', function () {
    $root = dirname(__DIR__, 3);
    $missing = [];
    $used = [];

    foreach (Finder::create()->files()->in($root . '/app')->name('*.php')->contains('/catch \([^)]*(UniqueConstraintViolation|Query|PDO|Deadlock)Exception/') as $file) {
        $path = 'app/' . str_replace('\\', '/', $file->getRelativePathname());

        foreach (catchesWithoutSavepoint($file->getContents()) as $place) {
            $key = $path . '::' . Str::before($place, ':');
            isset(CAUGHT_WITHOUT_SAVEPOINT[$key]) ? $used[] = $key : $missing[] = "{$path} in {$place}";
        }
    }

    expect($missing)->toBe([])
        ->and(array_values(array_unique($used)))->toEqualCanonicalizing(array_keys(CAUGHT_WITHOUT_SAVEPOINT));
});

it('notices a catch without a savepoint and accepts one with it', function () {
    $method = fn (string $try) => "<?php class A { function save() { try { {$try} } catch (\\Illuminate\\Database\\QueryException) { return null; } } }";

    expect(catchesWithoutSavepoint($method('$row->save();')))->toBe(['save:1'])
        ->and(catchesWithoutSavepoint($method('Savepoint::run($connection, fn () => $row->save());')))->toBe([])
        ->and(catchesWithoutSavepoint($method('DB::transaction(fn () => $row->save());')))->toBe([])
        ->and(catchesWithoutSavepoint($method('Row::query()->firstOrCreate([]);')))->toBe([]);
});
