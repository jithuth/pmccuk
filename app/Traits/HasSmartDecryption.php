<?php

namespace App\Traits;

use Illuminate\Support\Facades\Crypt;

trait HasSmartDecryption
{
    /**
     * Override the default getAttribute to automatically intercept
     * and decrypt encrypted data.
     */
    public function getAttribute($key)
    {
        $value = parent::getAttribute($key);

        // We only care about potential encrypted strings
        if (is_string($value) && str_starts_with($value, 'eyJ')) {
            try {
                return Crypt::decryptString($value);
            } catch (\Exception $e) {
                // If decryption fails, return the raw string
                return $value;
            }
        }

        return $value;
    }

    /**
     * Override attributesToArray so JSON serialization (e.g. response()->json($model), toArray())
     * cleanly decrypts any encrypted values.
     */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        foreach ($attributes as $key => $value) {
            if (is_string($value) && str_starts_with($value, 'eyJ')) {
                try {
                    $attributes[$key] = Crypt::decryptString($value);
                } catch (\Throwable $e) {
                    // Keep original value if decryption fails
                }
            }
        }

        return $attributes;
    }

    /**
     * Override setAttribute to automatically encrypt designated attributes when assigned.
     * Avoids naive prefix checks by verifying whether the value is already a valid encrypted payload.
     */
    public function setAttribute($key, $value)
    {
        if (is_string($value) && $value !== '' && $this->isEncryptableAttribute($key)) {
            $alreadyEncrypted = false;
            if (str_starts_with($value, 'eyJ')) {
                try {
                    Crypt::decryptString($value);
                    $alreadyEncrypted = true;
                } catch (\Throwable $e) {
                    $alreadyEncrypted = false;
                }
            }
            if (!$alreadyEncrypted) {
                $value = Crypt::encryptString($value);
            }
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * Determine if an attribute should be encrypted.
     */
    public function isEncryptableAttribute(string $key): bool
    {
        if (property_exists($this, 'encryptable') && is_array($this->encryptable)) {
            return in_array($key, $this->encryptable, true);
        }
        return false;
    }
}
