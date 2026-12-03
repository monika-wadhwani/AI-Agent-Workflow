<?php

namespace App\Models;

use App\Enums\StepStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RunStep extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['run_id', 'position', 'tool_call_id', 'tool_name', 'input', 'output', 'status', 'expires_at',
    'preview','target_state'];

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'status' => StepStatus::class,
            'expires_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    public function inputHash(): string
    {
        $payload = json_encode(
            [$this->tool_name, self::canonical($this->input ?? [])],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $payload);
    }

    /** Sort keys recursively so the same arguments always give the same hash. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn ($item) => self::canonical($item), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
