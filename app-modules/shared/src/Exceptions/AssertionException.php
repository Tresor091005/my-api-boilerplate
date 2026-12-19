<?php

declare(strict_types=1);

namespace Lahatre\Shared\Exceptions;

use Exception;
use Illuminate\Support\Str;
use ReflectionMethod;

abstract class AssertionException extends Exception
{
    /** Stable code answered to the client, such as `sale.customer_inactive`. */
    private string $errorCode;

    /**
     * AssertionException constructor.
     *
     * @param  string  $message  Exception message.
     * @param  array<string, mixed>  $context  Data the caller may see; answered in every environment.
     */
    public function __construct(string $message = '', protected array $context = [])
    {
        parent::__construct($message);

        $this->errorCode = static::codeFor(static::class, $this->factoryName());
    }

    /**
     * The code of an exception built by the given factory: `<exception>.<factory>` in snake_case,
     * or the exception part alone when it is built without a factory.
     *
     * @param  class-string<self>  $exceptionClass
     */
    public static function codeFor(string $exceptionClass, ?string $factory): string
    {
        $exception = Str::snake(Str::beforeLast(class_basename($exceptionClass), 'Exception'));

        return $factory === null ? $exception : $exception.'.'.Str::snake($factory);
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return $this->context;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /** HTTP status answered for the whole family; override only when the client must treat it differently. */
    public function status(): int
    {
        return 422;
    }

    /** Lets a factory answer its own code instead of the derived one. */
    protected function withErrorCode(string $code): static
    {
        $this->errorCode = $code;

        return $this;
    }

    /** The innermost public static method of this class on the call stack, which is the factory that built it. */
    private function factoryName(): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
            // A factory may be declared on a parent exception class, which is the frame's class then.
            $class = $frame['class'] ?? null;

            if ($class === null || $class === self::class || ($frame['type'] ?? null) !== '::' || !is_a(static::class, $class, true)) {
                continue;
            }

            $method = new ReflectionMethod($class, $frame['function']);

            if ($method->isPublic() && $method->isStatic()) {
                return $method->getName();
            }
        }

        return null;
    }
}
