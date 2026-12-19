<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A sanctions list that exists only as a table on a web page, with the text
 * of the table at the last check (SanctionsPageWatch).
 *
 * @property int $id
 * @property string $page
 * @property string $url
 * @property string|null $content_hash
 * @property string|null $content
 * @property Carbon|null $checked_at
 * @property Carbon|null $changed_at
 * @property Carbon|null $failing_since
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SepaWatchedPage extends Model
{
    protected $table = 'sepa_watched_pages';

    protected $guarded = ['id'];

    protected $casts = [
        'checked_at'    => 'datetime',
        'changed_at'    => 'datetime',
        'failing_since' => 'datetime',
    ];
}
