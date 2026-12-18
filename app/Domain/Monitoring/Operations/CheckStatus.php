<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Operations;

enum CheckStatus: string
{
    case Ok = 'ok';
    case Warn = 'warn';
    case Fail = 'fail';

    public function weight(): int
    {
        return match ($this) {
            self::Ok   => 0,
            self::Warn => 1,
            self::Fail => 2,
        };
    }

    /** The words an operator reads on the admin Operations page. */
    public function label(): string
    {
        return match ($this) {
            self::Ok   => 'Working',
            self::Warn => 'Needs a look',
            self::Fail => 'Needs action',
        };
    }
}
