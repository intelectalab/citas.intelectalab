<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformSavedReports
{
    public const LIMIT = 50;

    public const MAIL_ROWS = 40;

    private const TABLE = 'platform_saved_reports';

    private static function visible(User $user)
    {
        return DB::table(self::TABLE . ' as r')->where(fn ($q) => $q->where('r.user_id', $user->id)->orWhere('r.shared', true));
    }

    private static function own(User $user, string $id): object
    {
        $row = self::visible($user)->where('r.id', $id)->first('r.*');
        abort_unless($row !== null, 404, 'Ese reporte guardado ya no existe.');
        abort_unless($row->user_id === $user->id, 403, 'Solo quien guardó el reporte puede cambiarlo.');

        return $row;
    }

    private static function stored(object $row): array
    {
        return json_decode((string) $row->definition, true) ?: [];
    }

    private static function present(object $row, User $user): array
    {
        $definition = self::stored($row);
        $definition['filters'] = (object) ($definition['filters'] ?? []);
        $mine = $row->user_id === $user->id;

        return [
            'id'         => $row->id,
            'name'       => $row->name,
            'shared'     => (bool) $row->shared,
            'mine'       => $mine,
            'by'         => $mine ? null : (trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')) ?: null),
            'definition' => $definition,
            'schedule'   => $mine && $row->frequency ? [
                'frequency'   => $row->frequency,
                'recipients'  => json_decode((string) $row->recipients, true) ?: [],
                'next_run_at' => Carbon::parse($row->next_run_at)->toIso8601String(),
                'last_run_at' => $row->last_run_at ? Carbon::parse($row->last_run_at)->toIso8601String() : null,
                'last_error'  => $row->last_error,
            ] : null,
        ];
    }

    private static function show(string $id, User $user): array
    {
        return self::present(DB::table(self::TABLE)->where('id', $id)->first(), $user);
    }

    public static function listFor(User $user): array
    {
        return Rls::bypass(fn () => self::visible($user)->leftJoin('users as u', 'u.id', '=', 'r.user_id')->orderByRaw('lower(r.name)')->orderBy('r.id')
            ->get(['r.*', 'u.first_name', 'u.last_name'])->map(fn (object $row) => self::present($row, $user))->all());
    }

    public static function create(User $user, array $data): array
    {
        return Rls::bypass(function () use ($user, $data) {
            if (DB::table(self::TABLE)->where('user_id', $user->id)->count() >= self::LIMIT) {
                ReportQuery::fail('name', 'Ya tienes ' . self::LIMIT . ' reportes guardados. Borra uno que no uses.');
            }

            $id = (string) Str::uuid();
            DB::table(self::TABLE)->insert([
                'id' => $id, 'user_id' => $user->id, 'name' => trim($data['name']), 'shared' => (bool) ($data['shared'] ?? false),
                'definition' => json_encode(PlatformReportQuery::from($data['definition'])->stored()), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return self::show($id, $user);
        });
    }

    public static function update(User $user, string $id, array $data): array
    {
        return Rls::bypass(function () use ($user, $id, $data) {
            $row = self::own($user, $id);
            $definition = isset($data['definition']) ? PlatformReportQuery::from($data['definition'])->stored() : null;

            if ($definition && $row->frequency) {
                self::movable($definition);
            }

            DB::table(self::TABLE)->where('id', $row->id)->update(array_filter([
                'name'       => isset($data['name']) ? trim($data['name']) : null,
                'shared'     => array_key_exists('shared', $data) ? (bool) $data['shared'] : null,
                'definition' => $definition ? json_encode($definition) : null,
                'updated_at' => now(),
            ], fn ($value) => $value !== null));

            return self::show($row->id, $user);
        });
    }

    public static function delete(User $user, string $id): void
    {
        Rls::bypass(fn () => DB::table(self::TABLE)->where('id', self::own($user, $id)->id)->delete());
    }

    private static function movable(array $definition): void
    {
        if (($definition['period'] ?? null) === 'custom') {
            ReportQuery::fail('report', 'Este reporte tiene fechas fijas y saldría siempre igual. Guárdalo con un periodo como «Últimos 30 días».');
        }
    }

    public static function next(string $frequency): Carbon
    {
        $now = now(PlatformReports::ZONE);
        $day = $now->copy()->setTime(ReportSchedules::HOUR, 0);
        $at = match ($frequency) {
            'weekly'  => $day->startOfWeek(Carbon::MONDAY)->setTime(ReportSchedules::HOUR, 0),
            'monthly' => $day->startOfMonth()->setTime(ReportSchedules::HOUR, 0),
            default   => $day,
        };

        while ($at->lte($now)) {
            $at = match ($frequency) {
                'weekly'  => $at->addWeek(),
                'monthly' => $at->addMonthNoOverflow(),
                default   => $at->addDay(),
            };
        }

        return $at->utc();
    }

    public static function schedule(User $user, string $id, array $data): array
    {
        return Rls::bypass(function () use ($user, $id, $data) {
            $row = self::own($user, $id);
            self::movable(self::stored($row));
            $recipients = ReportSchedules::emails($data['recipients']);
            $team = DB::table('users')->whereNull('tenant_id')->where('status', 'active')->whereIn(DB::raw('lower(email)'), $recipients)->pluck('email')->map(fn ($email) => Str::lower($email))->all();
            $outside = array_values(array_diff($recipients, $team, json_decode((string) $row->recipients, true) ?: []));

            if ($outside && !filter_var($data['confirm_external'] ?? false, FILTER_VALIDATE_BOOL)) {
                throw ValidationException::withMessages(['confirm_external' => 'Estos correos no son del equipo de la plataforma y recibirán los ingresos: ' . implode(', ', $outside) . '. Confirma para continuar.']);
            }

            DB::table(self::TABLE)->where('id', $row->id)->update([
                'frequency' => $data['frequency'], 'recipients' => json_encode($recipients), 'next_run_at' => self::next($data['frequency']), 'last_error' => null, 'updated_at' => now(),
            ]);

            return self::show($row->id, $user);
        });
    }

    public static function unschedule(User $user, string $id): array
    {
        return Rls::bypass(function () use ($user, $id) {
            $row = self::own($user, $id);
            DB::table(self::TABLE)->where('id', $row->id)->update(['frequency' => null, 'recipients' => '[]', 'next_run_at' => null, 'last_error' => null, 'updated_at' => now()]);

            return self::show($row->id, $user);
        });
    }

    public static function runDue(): array
    {
        return Rls::bypass(function () {
            $done = ['sent' => 0, 'failed' => 0, 'stopped' => 0];

            foreach (DB::table(self::TABLE)->whereNotNull('frequency')->where('next_run_at', '<=', now())->orderBy('next_run_at')->limit(100)->get() as $row) {
                $claimed = DB::table(self::TABLE)->where('id', $row->id)->where('next_run_at', $row->next_run_at)->update(['next_run_at' => self::next($row->frequency), 'last_run_at' => now()]);

                if ($claimed !== 1) {
                    continue;
                }

                $user = User::whereNull('tenant_id')->where('status', 'active')->find($row->user_id);

                if (!$user || !$user->isSaasAdmin()) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['frequency' => null, 'next_run_at' => null, 'last_error' => 'Se detuvo: quien lo programó ya no administra la plataforma.']);
                    $done['stopped']++;

                    continue;
                }

                try {
                    $error = self::send($row, $user);
                } catch (\Throwable $e) {
                    report($e);
                    $error = 'No se pudo preparar el reporte. Se intentará en el próximo envío.';
                }

                DB::table(self::TABLE)->where('id', $row->id)->update(['last_error' => $error === null ? null : mb_substr($error, 0, 200)]);
                $done[$error === null ? 'sent' : 'failed']++;
            }

            return $done;
        });
    }

    private static function send(object $row, User $user): ?string
    {
        $query = PlatformReportQuery::from(self::stored($row));
        $body = self::mail($row->name, $query, Person::name($user));
        $failed = [];

        foreach (json_decode((string) $row->recipients, true) ?: [] as $email) {
            if (!PlatformMail::trySend($email, 'Reporte: ' . $row->name, $body)) {
                $failed[] = $email;
            }
        }

        return $failed ? 'No se pudo enviar a: ' . implode(', ', $failed) . '.' : null;
    }

    private static function mail(string $name, PlatformReportQuery $query, string $by): string
    {
        $intro = '<p>Hola:</p><p>Este es el reporte <strong>' . e($name) . '</strong> de la plataforma.</p><p>' . e(implode(' · ', $query->texts())) . '</p>';
        $end = '<p><a href="' . e(rtrim((string) config('app.frontend_url'), '/') . '/admin/reports') . '">Abrir los reportes</a></p>'
            . '<p style="font-size:12px;color:#64748b">' . e($by) . ' programó este envío. Si no quieres recibirlo, pídele que quite tu correo.</p>';

        if (!PlatformRules::get('report_table')) {
            return $intro . '<p>Entra a la consola para ver los números.</p>' . $end;
        }

        $table = $query->table();
        $types = array_map(fn ($metric) => PlatformReportQuery::METRICS[$metric]['type'], $query->stored()['metrics']);
        $text = fn ($value, int $index) => $index > 0 && is_float($value) && $types[$index - 1] === 'money' ? Currency::format($value, $query->currency()) : (string) $value;
        $line = fn (array $cells, string $tag) => '<tr>' . implode('', array_map(fn ($value, $index) => "<{$tag} align=\"" . ($index ? 'right' : 'left') . '" style="padding:6px 10px;border-bottom:1px solid #e2e8f0">' . e($text($value, $index)) . "</{$tag}>", $cells, array_keys($cells))) . '</tr>';
        $rows = array_slice($table['rows'], 0, self::MAIL_ROWS);
        $rest = count($table['rows']) - count($rows);

        return $intro . '<table cellspacing="0" cellpadding="0" style="border-collapse:collapse;width:100%">' . $line($table['headers'], 'th') . implode('', array_map(fn ($row) => $line($row, 'td'), $rows)) . $line($table['totals'], 'th') . '</table>'
            . ($rest > 0 ? "<p>Hay {$rest} filas más en la consola.</p>" : '')
            . $end;
    }
}
