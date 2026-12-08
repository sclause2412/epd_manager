<?php

declare(strict_types=1);

namespace App\Services\Elements;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class QrCodePayload
{
    public const TYPES = [
        'text' => 'Text',
        'url' => 'URL',
        'vcard' => 'vCard',
        'call' => 'Call',
        'geo' => 'Geolocation',
        'event' => 'Event',
        'wifi' => 'Wi-Fi',
    ];

    /**
     * @param  array<array-key, mixed>  $settings
     */
    public static function make(array $settings): string
    {
        $type = $settings['qr_type'] ?? 'text';
        if (! is_string($type) || ! isset(self::TYPES[$type])) {
            throw ValidationException::withMessages(['type' => __('Invalid QR code type.')]);
        }
        $data = $settings['qr_data'] ?? [];
        $input = ['type' => $type, 'data' => $data, 'value' => $settings['value'] ?? ''];
        $rules = [
            'data' => ['array'],
            'value' => ['nullable', 'string'],
        ];

        $fields = match ($type) {
            'url' => ['url' => ['required', 'string', 'url:http,https', 'max:2000']],
            'call' => ['phone' => ['required', 'string', 'max:50', 'regex:/^\+?[0-9][0-9 .()\-]*$/']],
            'geo' => [
                'latitude' => ['required', 'numeric', 'between:-90,90', 'regex:/^-?\d+(?:\.\d+)?$/'],
                'longitude' => ['required', 'numeric', 'between:-180,180', 'regex:/^-?\d+(?:\.\d+)?$/'],
            ],
            'vcard' => [
                'first_name' => ['required', 'string', 'max:200'],
                'last_name' => ['nullable', 'string', 'max:200'],
                'organization' => ['nullable', 'string', 'max:200'],
                'phone' => ['nullable', 'string', 'max:50', 'regex:/^\+?[0-9][0-9 .()\-]*$/'],
                'email' => ['nullable', 'string', 'email', 'max:254'],
                'url' => ['nullable', 'string', 'url:http,https', 'max:2000'],
            ],
            'event' => [
                'title' => ['required', 'string', 'max:200'],
                'start' => ['required', 'string', 'date_format:Y-m-d\TH:i'],
                'end' => ['required', 'string', 'date_format:Y-m-d\TH:i', 'after:data.start'],
                'location' => ['nullable', 'string', 'max:500'],
                'description' => ['nullable', 'string', 'max:2000'],
            ],
            'wifi' => [
                'ssid' => ['required', 'string', 'max:32', 'not_regex:/[\r\n]/', function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > 32) {
                        $fail((string) __('The network name must not exceed 32 bytes.'));
                    }
                }],
                'security' => ['required', 'string', Rule::in(['WPA', 'WEP', 'nopass'])],
                'password' => [is_array($data) && ($data['security'] ?? null) === 'nopass' ? 'nullable' : 'required', 'string', 'max:255', 'not_regex:/[\r\n]/'],
                'hidden' => ['required', 'boolean'],
            ],
            default => [],
        };
        foreach ($fields as $field => $fieldRules) {
            $rules['data.'.$field] = $fieldRules;
        }

        Validator::make($input, $rules)->validate();
        $data = is_array($data) ? $data : [];
        $value = match ($type) {
            'text' => self::field($input, 'value'),
            'url' => self::field($data, 'url'),
            'call' => 'tel:'.str_replace([' ', '.', '(', ')', '-'], '', self::field($data, 'phone')),
            'geo' => 'geo:'.self::coordinate($data, 'latitude').','.self::coordinate($data, 'longitude'),
            'vcard' => self::vCard($data),
            'event' => self::event($data),
            'wifi' => self::wifi($data),
        };

        if (! QrCodeMatrix::supportsValue($value)) {
            throw ValidationException::withMessages(['type' => __('QR code content must be valid UTF-8 and no more than :bytes bytes.', ['bytes' => QrCodeMatrix::MAX_VALUE_BYTES])]);
        }

        return $value;
    }

    /** @param array<array-key, mixed> $data */
    private static function vCard(array $data): string
    {
        $first = self::escapeText(self::field($data, 'first_name'));
        $last = self::escapeText(self::field($data, 'last_name'));
        $lines = ['BEGIN:VCARD', 'VERSION:3.0', 'N:'.$last.';'.$first.';;;', 'FN:'.trim($first.' '.$last)];
        foreach (['organization' => 'ORG', 'phone' => 'TEL', 'email' => 'EMAIL', 'url' => 'URL'] as $field => $property) {
            $value = self::field($data, $field);
            if ($value !== '') {
                $lines[] = $property.':'.($field === 'url' ? $value : self::escapeText($value));
            }
        }
        $lines[] = 'END:VCARD';

        return implode("\r\n", $lines);
    }

    /** @param array<array-key, mixed> $data */
    private static function event(array $data): string
    {
        $lines = [
            'BEGIN:VEVENT',
            'SUMMARY:'.self::escapeText(self::field($data, 'title')),
            'DTSTART:'.str_replace(['-', ':'], '', self::field($data, 'start')).'00',
            'DTEND:'.str_replace(['-', ':'], '', self::field($data, 'end')).'00',
        ];
        foreach (['location' => 'LOCATION', 'description' => 'DESCRIPTION'] as $field => $property) {
            $value = self::field($data, $field);
            if ($value !== '') {
                $lines[] = $property.':'.self::escapeText($value);
            }
        }
        $lines[] = 'END:VEVENT';

        return implode("\r\n", $lines);
    }

    /** @param array<array-key, mixed> $data */
    private static function wifi(array $data): string
    {
        $escape = static fn (string $value): string => str_replace(['\\', ';', ',', ':', '"'], ['\\\\', '\\;', '\\,', '\\:', '\\"'], $value);
        $security = self::field($data, 'security');
        $password = $security === 'nopass' ? '' : 'P:'.$escape(self::field($data, 'password')).';';

        return 'WIFI:T:'.$security.';S:'.$escape(self::field($data, 'ssid')).';'.$password.'H:'.($data['hidden'] ? 'true' : 'false').';;';
    }

    /** @param array<array-key, mixed> $data */
    private static function field(array $data, string $key): string
    {
        /** @var string $value */
        $value = $data[$key] ?? '';

        return $value;
    }

    /** @param array<array-key, mixed> $data */
    private static function coordinate(array $data, string $key): string
    {
        /** @var string|int|float $value */
        $value = $data[$key];

        return (string) $value;
    }

    private static function escapeText(string $value): string
    {
        return str_replace(['\\', "\r\n", "\r", "\n", ';', ','], ['\\\\', '\n', '\n', '\n', '\;', '\,'], $value);
    }
}
