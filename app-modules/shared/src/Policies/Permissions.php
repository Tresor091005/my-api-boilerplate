<?php

declare(strict_types=1);

namespace Lahatre\Shared\Policies;

use Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lahatre\Shared\Registries\MorphMapRegistry;
use ReflectionClass;

/**
 * The permission actions a policy checks on its own model.
 * Discovery creates `<morph alias>.<action>` for each of them.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Permissions
{
    /**
     * Attributes read per policy class: they never change at runtime.
     *
     * @var array<class-string, self|null>
     */
    private static array $declared = [];

    /**
     * @param  list<string>  $actions  Actions checked on the policy's model.
     * @param  list<string>  $withoutView  Declared actions that do not grant `view` of the model.
     */
    public function __construct(
        public readonly array $actions,
        public readonly array $withoutView = [],
    ) {}

    /**
     * The attribute a policy class declares, if any.
     *
     * @param  class-string|object  $policy
     */
    public static function of(string|object $policy): ?self
    {
        $class = is_string($policy) ? $policy : $policy::class;

        if (!array_key_exists($class, self::$declared)) {
            $attributes = new ReflectionClass($class)->getAttributes(self::class);
            self::$declared[$class] = $attributes === [] ? null : $attributes[0]->newInstance();
        }

        return self::$declared[$class];
    }

    /**
     * The actions declared by the policy of a model: none without policy or attribute.
     *
     * @param  class-string<Model>|Model  $model
     * @return list<string>
     */
    public static function actionsOf(string|Model $model): array
    {
        $policy = Gate::getPolicyFor($model);

        return $policy === null ? [] : (self::of($policy)?->actions ?? []);
    }

    /**
     * The declared actions that grant `view` of the model: none when its policy does not declare `view`.
     *
     * @param  class-string<Model>|Model  $model
     * @return list<string>
     */
    public static function actionsGrantingViewOf(string|Model $model): array
    {
        $policy = Gate::getPolicyFor($model);
        $permissions = $policy === null ? null : self::of($policy);

        if ($permissions === null || !in_array('view', $permissions->actions, true)) {
            return [];
        }

        return array_values(array_diff($permissions->actions, ['view'], $permissions->withoutView));
    }

    /**
     * The `<alias>.view` names granted by the given permission names without being among them.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function impliedViews(array $names): array
    {
        $registry = app(MorphMapRegistry::class);
        $implied = [];

        foreach ($names as $name) {
            [$alias, $action] = array_pad(explode('.', $name, 2), 2, '');
            $model = $registry->getModel($alias);
            $view = "{$alias}.view";

            if ($model !== null && !in_array($view, $names, true) && in_array($action, self::actionsGrantingViewOf($model), true)) {
                $implied[$view] = $view;
            }
        }

        return array_values($implied);
    }
}
