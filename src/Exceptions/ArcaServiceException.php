<?php

namespace Ceneka\Arca\Exceptions;

/**
 * ARCA answered with an Errors block, or rejected the access ticket (code
 * 600) as a fault.
 */
class ArcaServiceException extends ArcaException
{
    /**
     * @param  list<array{code: int, message: string}>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        $messages = array_map(
            static fn (array $error): string => "[{$error['code']}] {$error['message']}",
            $errors,
        );

        parent::__construct(implode(' ', $messages));
    }

    public function hasCode(int ...$codes): bool
    {
        foreach ($this->errors as $error) {
            if (in_array($error['code'], $codes, true)) {
                return true;
            }
        }

        return false;
    }
}
