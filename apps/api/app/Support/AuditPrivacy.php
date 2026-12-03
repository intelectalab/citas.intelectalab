<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Support\Str;

class AuditPrivacy
{
    public const HIDDEN = 'Dato personal oculto';

    public const CHANGED = 'Cambió';

    public const ADDED = 'Registrado';

    public const REMOVED = 'Se borró';

    public const ENTITIES = [
        'customer',
        'customer_dependent',
        'customer_account',
        'portal_user',
        'waitlist_entry',
        'walkin',
        'complaint',
        'web_lead',
        'care_record',
    ];

    private const KEYS = [
        'email', 'correo', 'correo_electronico', 'customer_email', 'contact_email',
        'phone', 'telefono', 'celular', 'mobile', 'cellphone', 'whatsapp', 'customer_phone', 'contact_phone',
        'emergency_contact_name', 'emergency_contact_phone', 'contacto_de_emergencia', 'telefono_de_emergencia',
        'document', 'document_number', 'documento', 'numero_de_documento', 'dni', 'ruc_cliente',
        'address', 'direccion', 'postal_code', 'codigo_postal',
        'birth_date', 'birthdate', 'fecha_de_nacimiento', 'nacimiento',
        'medical_notes', 'notas_medicas', 'blood_type', 'grupo_sanguineo', 'allergies', 'alergias',
        'health', 'salud', 'health_notes', 'conditions', 'notes', 'notas', 'alert', 'alerta',
    ];

    private const MARKERS = [self::HIDDEN, self::CHANGED, self::ADDED, self::REMOVED, 'Borrados', 'Borradas'];

    public static function applies(?string $entityType, mixed $actor = null): bool
    {
        return in_array($entityType, self::ENTITIES, true) || $actor instanceof Customer;
    }

    public static function personal(string|int $key): bool
    {
        $normal = Str::of(Str::ascii((string) $key))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->value();

        return in_array($normal, self::KEYS, true);
    }

    public static function scrub(?array $before, ?array $after): array
    {
        $before ??= [];
        $after ??= [];
        $from = [];
        $to = [];

        foreach (array_unique(array_merge(array_keys($before), array_keys($after)), SORT_REGULAR) as $key) {
            $hasFrom = array_key_exists($key, $before);
            $hasTo = array_key_exists($key, $after);
            $old = $hasFrom ? $before[$key] : null;
            $new = $hasTo ? $after[$key] : null;

            if (!self::personal($key)) {
                if (is_array($old) && !array_is_list($old) || is_array($new) && !array_is_list($new)) {
                    [$nestedFrom, $nestedTo] = self::scrub(is_array($old) ? $old : null, is_array($new) ? $new : null);
                    if ($hasFrom) {
                        $from[$key] = is_array($old) ? $nestedFrom : $old;
                    }
                    if ($hasTo) {
                        $to[$key] = is_array($new) ? $nestedTo : $new;
                    }
                    continue;
                }

                if ($hasFrom) {
                    $from[$key] = $old;
                }
                if ($hasTo) {
                    $to[$key] = $new;
                }
                continue;
            }

            if ($hasFrom) {
                $from[$key] = self::blank($old) || self::marker($old) ? $old : self::HIDDEN;
            }

            if ($hasTo) {
                $to[$key] = match (true) {
                    self::blank($new), self::marker($new) => $new,
                    $hasFrom && $old == $new                => self::HIDDEN,
                    $hasFrom && !self::blank($old)          => self::CHANGED,
                    default                                 => self::ADDED,
                };
            }
        }

        return [$before === [] && $from === [] ? null : $from, $after === [] && $to === [] ? null : $to];
    }

    public static function clean(?array $before, ?array $after): array
    {
        [$from, $to] = self::scrub($before, $after);

        return [$before === null ? null : $from, $after === null ? null : $to];
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private static function marker(mixed $value): bool
    {
        return is_string($value) && in_array($value, self::MARKERS, true);
    }
}
