<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Lahatre\Shared\Policies\BasePolicy;
use Lahatre\Shared\Policies\Permissions;
use Lahatre\Shared\Support\ModelFinder;
use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

/**
 * Every policy class of the modules with its parsed methods.
 *
 * @return list<array{class: class-string, file: string, methods: list<ClassMethod>}>
 */
function permissionPolicySources(): array
{
    $parser = new ParserFactory()->createForHostVersion();
    $finder = new NodeFinder;
    $policies = [];

    foreach (new Finder()->files()->in(base_path('app-modules'))->path('#/src/Policies/#')->name('*Policy.php') as $file) {
        $traverser = new NodeTraverser(new NameResolver);
        $statements = $traverser->traverse($parser->parse($file->getContents()) ?? []);
        $class = $finder->findFirstInstanceOf($statements, Class_::class);

        if ($class === null || !is_subclass_of((string) $class->namespacedName, BasePolicy::class)) {
            continue;
        }

        $policies[] = [
            'class'   => (string) $class->namespacedName,
            'file'    => $file->getRelativePathname(),
            'methods' => $class->getMethods(),
        ];
    }

    return $policies;
}

function isPermissionCheck(Node $node): bool
{
    return $node instanceof MethodCall
        && $node->var instanceof Variable && $node->var->name === 'this'
        && $node->name instanceof Identifier
        && in_array($node->name->toString(), ['canModel', 'canOnModel'], true);
}

/**
 * The models each policy is the policy of.
 *
 * @return array<class-string, list<class-string>>
 */
function permissionPolicyModels(): array
{
    $models = [];

    foreach (ModelFinder::getAllModels() as $model) {
        $policy = Gate::getPolicyFor($model);

        if ($policy !== null) {
            $models[$policy::class][] = $model;
        }
    }

    return $models;
}

/**
 * Every canModel / canOnModel call of the policies, with its literal action and checked model when known.
 *
 * @return list<array{where: string, action: string|null, model: class-string|null}>
 */
function permissionPolicyChecks(): array
{
    $finder = new NodeFinder;
    $policyModels = permissionPolicyModels();
    $checks = [];

    foreach (permissionPolicySources() as $policy) {
        $ownModels = $policyModels[$policy['class']] ?? [];
        $ownModel = count($ownModels) === 1 ? $ownModels[0] : null;

        foreach ($policy['methods'] as $method) {
            foreach ($finder->find($method->stmts ?? [], isPermissionCheck(...)) as $call) {
                /** @var MethodCall $call */
                $action = $call->getArgs()[0]->value ?? null;
                $target = $call->getArgs()[1]->value ?? null;

                $checks[] = [
                    'where'  => "{$policy['file']}:{$call->getStartLine()} ({$method->name}())",
                    'action' => $action instanceof String_ ? $action->value : null,
                    'model'  => match (true) {
                        $target instanceof Variable => $ownModel,
                        $target instanceof ClassConstFetch && $target->class instanceof Name
                            && $target->name instanceof Identifier && $target->name->toString() === 'class' => $target->class->toString(),
                        default                                                                             => null,
                    },
                ];
            }
        }
    }

    return $checks;
}

it('checks permissions with a string literal action only', function (): void {
    $dynamic = array_column(array_filter(permissionPolicyChecks(), fn (array $check): bool => $check['action'] === null), 'where');

    expect($dynamic)->toBe([], 'Write the permission action as a string literal so it can be checked against #[Permissions].');
});

it('checks only actions declared by the policy of the model checked', function (): void {
    $undeclared = [];

    foreach (permissionPolicyChecks() as $check) {
        if ($check['model'] === null) {
            $undeclared[] = "{$check['where']}: checked model cannot be resolved (use \$model or X::class)";
        } elseif ($check['action'] !== null && !in_array($check['action'], Permissions::actionsOf($check['model']), true)) {
            $undeclared[] = "{$check['where']}: {$check['action']} is not declared by the policy of {$check['model']}";
        }
    }

    expect($undeclared)->toBe([]);
});

it('checks every declared action in at least one policy', function (): void {
    $checked = array_map(fn (array $check): string => "{$check['model']}.{$check['action']}", permissionPolicyChecks());
    $unchecked = [];

    foreach (permissionPolicyModels() as $policy => $models) {
        foreach (Permissions::of($policy)->actions ?? [] as $action) {
            foreach ($models as $model) {
                if (!in_array("{$model}.{$action}", $checked, true)) {
                    $unchecked[] = "{$policy}: {$action}";
                }
            }
        }
    }

    expect($unchecked)->toBe([], 'Remove the action from #[Permissions] or check it.');
});

it('declares permissions only on the policy of exactly one model, with withoutView among its actions', function (): void {
    $policyModels = permissionPolicyModels();
    $failures = [];

    foreach (permissionPolicySources() as $policy) {
        $permissions = Permissions::of($policy['class']);

        if ($permissions === null) {
            continue;
        }

        $models = $policyModels[$policy['class']] ?? [];

        if (count($models) !== 1) {
            $failures[] = "{$policy['class']} is the policy of ".count($models).' model(s)';
        }

        foreach (array_diff($permissions->withoutView, $permissions->actions) as $action) {
            $failures[] = "{$policy['class']}: withoutView entry {$action} is not a declared action";
        }
    }

    expect($failures)->toBe([]);
});

it('never joins two permission checks with OR', function (): void {
    $finder = new NodeFinder;
    $failures = [];

    foreach (permissionPolicySources() as $policy) {
        foreach ($policy['methods'] as $method) {
            $ors = $finder->find($method->stmts ?? [], fn (Node $node): bool => $node instanceof BooleanOr || $node instanceof LogicalOr);

            foreach ($ors as $or) {
                /** @var BooleanOr|LogicalOr $or */
                if ($finder->findFirst($or->left, isPermissionCheck(...)) !== null
                    && $finder->findFirst($or->right, isPermissionCheck(...)) !== null) {
                    $failures[] = "{$policy['file']}:{$or->getStartLine()} ({$method->name}())";
                }
            }
        }
    }

    expect($failures)->toBe([], 'An ability needing several permissions requires each of them (AND).');
});
