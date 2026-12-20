<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Database\QueryException;

/**
 * The switches an admin sets for the website and the mobile app together.
 */
class AppControls
{
    public const array DEFAULTS = [
        'announcement' => '',
        'maintenance_enabled' => false,
        'maintenance_message' => 'Sansom is being updated. Please try again soon.',
        'registration_enabled' => true,
        'ai_enabled' => true,
        'import_enabled' => true,
    ];

    /** @return array{announcement: string, maintenance_enabled: bool, maintenance_message: string, registration_enabled: bool, ai_enabled: bool, import_enabled: bool} */
    public function all(): array
    {
        try {
            $saved = AppSetting::query()->whereIn('key', array_keys(self::DEFAULTS))->get()->pluck('value', 'key')->all();
        } catch (QueryException) {
            // Before its table exists, everything is simply switched on.
            $saved = [];
        }

        return [...self::DEFAULTS, ...$saved];
    }

    public function isOn(string $control): bool
    {
        return $this->all()[$control] === true;
    }

    /** @param array<string, bool|string> $values */
    public function update(array $values): void
    {
        foreach ($values as $key => $value) {
            AppSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }
    }
}
