<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One message in the CENTROlink simulator: to_system (we sent it) or
 * from_system (the simulator sends it to us).
 *
 * @property int $id
 * @property string $direction
 * @property string $message_type
 * @property string $xml
 * @property Carbon|null $processed_at
 */
class SimulatorMessage extends Model
{
    public const TO_SYSTEM = 'to_system';

    public const FROM_SYSTEM = 'from_system';

    protected $table = 'sepa_simulator_messages';

    protected $fillable = ['direction', 'message_type', 'xml', 'processed_at'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
