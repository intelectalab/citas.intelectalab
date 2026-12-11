<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\CareRecord;
use App\Models\CareRecordAddendum;
use App\Models\CareRecordFile;
use App\Models\CareRecordRead;
use App\Models\Professional;
use App\Models\RecordTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AppointmentFlow;
use App\Support\Audit;
use App\Support\RecordFields;
use App\Support\Search;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use App\Support\Access;

class CareRecordController extends Controller
{
    private const LOCAL_FORMAT = 'Y-m-d\TH:i';
    private const RELATIONS = ['customer', 'dependent', 'professional', 'author', 'appointment.service', 'addenda.author'];

    private const EMERGENCY_ACTION = 'care_record.emergency_access';

    private const EMERGENCY_MINUTES = 30;

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant, 403);

        return $tenant->loadMissing('settings');
    }

    private function ownProfessionalId(User $user): ?string
    {
        if ($user->isTenantAdmin() || $user->allows('records.all')) {
            return null;
        }

        $professionalId = Professional::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->value('id');

        if ($professionalId) {
            return $professionalId;
        }

        $restricted = Access::scopeOf($user) === 'own' || $user->roles()->where('slug', 'professional')->exists();

        return $restricted ? 'none' : null;
    }

    private function appointment(Request $request, string $id): Appointment
    {
        $appointment = Appointment::where('tenant_id', $this->tenant($request)->id)
            ->with(['customer', 'dependent', 'service', 'professional', 'branch'])
            ->findOrFail($id);

        $own = $this->ownProfessionalId($request->user());
        \App\Support\Access::outOfScopeIf($own && $appointment->professional_id !== $own, 'Solo puedes ver las fichas de tus propias citas.');
        Access::assertBranch($request->user(), $appointment->branch_id);

        return $appointment;
    }

    private function templateFor(Appointment $appointment): ?RecordTemplate
    {
        return RecordTemplate::where('tenant_id', $appointment->tenant_id)
            ->where('status', 'active')
            ->whereHas('services', fn ($q) => $q->where('services.id', $appointment->service_id))
            ->first();
    }

    private function canRead(CareRecord $record, User $user): bool
    {
        if (!$record->is_private || $record->created_by === $user->id) {
            return true;
        }

        return AuditEvent::where('entity_id', $record->id)
            ->where('action', self::EMERGENCY_ACTION)
            ->where('actor_user_id', $user->id)
            ->where('created_at', '>', now()->subMinutes(self::EMERGENCY_MINUTES))
            ->exists();
    }

    private function isOwn(CareRecord $record, User $user): bool
    {
        return !$record->is_private || $record->created_by === $user->id;
    }

    private const READ_REPEAT_MINUTES = 10;

    private function logRead(Request $request, CareRecord $record, string $action): void
    {
        $user = $request->user();

        if (!$user || !$this->canRead($record, $user)) {
            return;
        }

        if (!$request->attributes->has('care_reads_ready')) {
            $request->attributes->set('care_reads_ready', Schema::hasTable('care_record_reads'));
        }

        if (!$request->attributes->get('care_reads_ready')) {
            return;
        }

        $recent = CareRecordRead::where('care_record_id', $record->id)
            ->where('user_id', $user->id)
            ->where('action', $action)
            ->where('created_at', '>', now()->subMinutes(self::READ_REPEAT_MINUTES))
            ->exists();

        if ($recent) {
            return;
        }

        CareRecordRead::create([
            'tenant_id'      => $record->tenant_id,
            'care_record_id' => $record->id,
            'user_id'        => $user->id,
            'action'         => $action,
            'by_emergency'   => !$this->isOwn($record, $user),
            'ip_address'     => $request->ip(),
        ]);
    }

    private function withReads(array $presented, CareRecord $record, Tenant $tenant, User $user): array
    {
        $allowed = $user->allows('audit.view');

        return $presented + [
            'can_see_reads' => $allowed,
            'reads'         => $allowed ? $this->readsFor($record, $tenant) : [],
        ];
    }

    private function readsFor(CareRecord $record, Tenant $tenant): array
    {
        if (!Schema::hasTable('care_record_reads')) {
            return [];
        }

        $timezone = $this->timezone($tenant);

        return CareRecordRead::where('care_record_id', $record->id)
            ->with('user:id,first_name,last_name')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn (CareRecordRead $read) => [
                'by'           => $read->user ? \App\Support\Person::name($read->user) : 'Cuenta borrada',
                'action'       => $read->action,
                'by_emergency' => $read->by_emergency,
                'at'           => $read->created_at?->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT),
            ])
            ->all();
    }

    public function emergencyAccess(Request $request, string $careRecord)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();

        abort_unless($user->allows('records.emergency'), 403, 'Tu cuenta no tiene permiso para pedir acceso de emergencia a una ficha privada.');

        $record = CareRecord::where('tenant_id', $tenant->id)->with(self::RELATIONS)->findOrFail($careRecord);

        $validated = $request->validate(
            ['reason' => 'required|string|min:10|max:500'],
            ['reason.required' => 'Escribe el motivo del acceso.', 'reason.min' => 'Explica el motivo con al menos 10 caracteres.'],
        );

        if (!$record->is_private || $record->created_by === $user->id) {
            throw ValidationException::withMessages(['reason' => 'Esta ficha no necesita acceso de emergencia.']);
        }

        AuditEvent::create([
            'tenant_id'     => $tenant->id,
            'actor_user_id' => $user->id,
            'action'        => self::EMERGENCY_ACTION,
            'entity_type'   => 'care_record',
            'entity_id'     => $record->id,
            'ip_address'    => $request->ip(),
            'user_agent'    => substr((string) $request->userAgent(), 0, 500),
            'after_data'    => [
                'reason'      => trim($validated['reason']),
                'customer_id' => $record->customer_id,
                'author_id'   => $record->created_by,
            ],
        ]);

        \App\Support\Notifier::emergencyAccess($tenant, $record, $user, trim($validated['reason']));
        $this->logRead($request, $record, 'emergency');

        return response()->json($this->present($record, $tenant, $user));
    }

    public function pdf(Request $request, string $careRecord)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $record = $this->find($request, $careRecord);

        abort_unless($this->canRead($record, $user), 403, 'Esta ficha es privada: solo la ve quien la escribió.');
        $this->logRead($request, $record, 'pdf');

        $part = $this->pdfPart($record, $tenant, $user);
        $data = $part['record'];
        $document = self::pdfDocument($tenant);

        $html = view('records.pdf', $part + [
            'company' => $tenant->name,
            'document' => $document,
            'color'   => $document['color'],
            'client'  => $tenant->vocabulary()['client'],
            'pro'     => $tenant->vocabulary()['pro'],
            'dependentLabel' => $tenant->vocabulary()['dependent'],
            'printedAt' => now($this->timezone($tenant))->format('d/m/Y H:i'),
            'printedBy' => \App\Support\Person::name($user),
        ])->render();

        $name = 'Ficha ' . ($data['appointment']['code'] ?? '') . ' ' . ($data['customer']['name'] ?? '');
        $name = trim(preg_replace('/[^\pL\pN \-]+/u', '', $name)) ?: 'Ficha';

        return response(\App\Support\Documents::pdf($html), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . \Illuminate\Support\Str::ascii($name) . '.pdf"',
        ]);
    }

    public function share(Request $request, string $careRecord)
    {
        abort_unless(CareRecord::sharingReady(), 503, 'Falta actualizar la base de datos para compartir fichas: ejecuta php artisan migrate.');
        $tenant = $this->tenant($request);
        $user = $request->user();
        $record = $this->find($request, $careRecord);
        $shared = $request->validate(['shared' => 'required|boolean'])['shared'];

        abort_unless($this->canRead($record, $user) && $this->isOwn($record, $user), 403, 'Esta ficha es privada: solo la comparte quien la escribió.');

        if ($record->status === CareRecord::DRAFT) {
            throw ValidationException::withMessages(['shared' => 'Firma la ficha antes de compartirla con el cliente.']);
        }

        $record->forceFill(['shared_with_customer' => (bool) $shared, 'shared_at' => $shared ? now() : null])->save();
        $this->audit($request, $shared ? 'record.shared_with_customer' : 'record.unshared_with_customer', $record, $record->appointment instanceof Appointment ? $record->appointment : null);

        return response()->json($this->present($record->fresh(self::RELATIONS), $tenant, $user));
    }

    public static function forCustomer(Tenant $tenant, CareRecord $record, bool $full): array
    {
        $local = fn (?\Carbon\CarbonInterface $date) => $date?->copy()->setTimezone($tenant->zone())->format(self::LOCAL_FORMAT);
        $fields = collect((array) ($record->template_snapshot ?? []))->filter(fn (array $f) => $full || !empty($f['for_customer']))->values()->all();
        $data = (array) ($record->data ?? []);
        $appointment = $record->appointment instanceof Appointment ? $record->appointment : null;
        $customer = $record->customer instanceof \App\Models\Customer ? $record->customer : null;
        $dependent = $record->dependent instanceof \App\Models\CustomerDependent ? $record->dependent : null;

        return [
            'id'            => $record->id,
            'status'        => CareRecord::SIGNED,
            'template_name' => $record->template_name,
            'created_at'    => $local($record->created_at),
            'signed_at'     => $local($record->signed_at),
            'author'        => $record->author ? \App\Support\Person::name($record->author) : null,
            'appointment'   => $appointment ? [
                'code'      => $appointment->code,
                'starts_at' => $local($appointment->starts_at),
                'service'   => $appointment->service instanceof \App\Models\Service ? $appointment->service->name : null,
            ] : null,
            'customer'      => $customer ? ['id' => $customer->id, 'code' => $customer->code, 'name' => \App\Support\Person::name($customer)] : null,
            'dependent'     => $dependent ? ['id' => $dependent->id, 'name' => $dependent->name] : null,
            'professional'  => $record->professional instanceof Professional ? $record->professional->display_name : null,
            'consent_accepted' => $record->consent_accepted,
            'consent_text'  => $full ? $record->consent_text : null,
            'customer_signed_at' => CareRecord::customerSignatureReady() && $record->customer_signature_path ? $local($record->customer_signed_at) : null,
            'fields'        => $fields,
            'data'          => $data,
            'addenda'       => $full ? self::customerAddenda($record, $local) : [],
        ];
    }

    private static function customerAddenda(CareRecord $record, callable $local): array
    {
        $list = [];

        foreach ($record->addenda as $note) {
            if ($note instanceof CareRecordAddendum) {
                $list[] = [
                    'note' => $note->note,
                    'by'   => $note->author ? \App\Support\Person::name($note->author) : null,
                    'at'   => $local($note->created_at),
                ];
            }
        }

        return $list;
    }

    private static function pdfDocument(Tenant $tenant): array
    {
        $tenant->loadMissing(['company', 'businessType']);

        return \App\Support\Documents::forPdf($tenant);
    }

    public static function portalPdf(Tenant $tenant, CareRecord $record): \Illuminate\Http\Response
    {
        $data = self::forCustomer($tenant, $record->loadMissing(self::RELATIONS), true);
        $document = self::pdfDocument($tenant);
        $professional = $record->professional instanceof Professional ? $record->professional : null;

        $html = view('records.pdf', [
            'record'   => $data,
            'values'   => $data['data'],
            'signer'   => [
                'image'   => $professional ? \App\Support\Documents::dataUri(\App\Support\Documents::professionalSignaturePath($professional)) : null,
                'license' => $professional?->license_number,
                'customer_image' => self::customerSignatureImage($record),
            ],
            'company'  => $tenant->name,
            'document' => $document,
            'color'    => $document['color'],
            'client'   => $tenant->vocabulary()['client'],
            'pro'      => $tenant->vocabulary()['pro'],
            'dependentLabel' => $tenant->vocabulary()['dependent'],
            'printedAt' => now($tenant->zone())->format('d/m/Y H:i'),
            'printedBy' => $data['customer']['name'] ?? 'el cliente',
        ])->render();

        $name = trim(preg_replace('/[^\pL\pN \-]+/u', '', 'Ficha ' . ($data['template_name'] ?? '') . ' ' . substr((string) ($data['signed_at'] ?? ''), 0, 10))) ?: 'Ficha';

        return response(\App\Support\Documents::pdf($html), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . \Illuminate\Support\Str::ascii($name) . '.pdf"',
        ]);
    }
    private const SIGNATURE_NOT_READY = 'Falta actualizar la base de datos para la firma del cliente: ejecuta php artisan migrate.';

    public static function customerSignatureImage(CareRecord $record): ?string
    {
        return CareRecord::customerSignatureReady() && $record->customer_signature_path
            ? \App\Support\Documents::dataUri($record->customer_signature_path)
            : null;
    }

    private static function dropCustomerSignature(CareRecord $record): void
    {
        if (!CareRecord::customerSignatureReady() || !$record->customer_signature_path) {
            return;
        }

        \App\Support\Files::disk()->delete($record->customer_signature_path);
        $record->customer_signature_path = null;
        $record->customer_signed_at = null;
    }

    public function customerSignature(Request $request, string $careRecord)
    {
        abort_unless(CareRecord::customerSignatureReady(), 503, self::SIGNATURE_NOT_READY);
        $record = $this->find($request, $careRecord);
        abort_unless($this->canRead($record, $request->user()), 403, 'Esta ficha es privada: solo la ve quien la escribió.');
        abort_unless($record->customer_signature_path && \App\Support\Files::disk()->exists($record->customer_signature_path), 404);

        return \App\Support\Files::serve($record->customer_signature_path, ['Cache-Control' => 'private, no-store']);
    }

    public function saveCustomerSignature(Request $request, string $careRecord)
    {
        abort_unless(CareRecord::customerSignatureReady(), 503, self::SIGNATURE_NOT_READY);
        $tenant = $this->tenant($request);
        $user = $request->user();
        $record = $this->find($request, $careRecord);
        abort_unless($this->canRead($record, $user), 403, 'Esta ficha es privada: solo la ve quien la escribió.');

        $validated = $request->validate(['signature' => 'required|string|max:700000'], [
            'signature.required' => 'Falta la firma: pídele que firme en el recuadro.',
            'signature.max'      => 'La firma es demasiado grande. Bórrala y vuelve a firmar.',
        ]);

        if ($record->currentStatus() === CareRecord::LOCKED) {
            throw ValidationException::withMessages(['signature' => 'La ficha ya está cerrada: no se puede cambiar la firma.']);
        }

        if ($record->customer_signature_path && $record->status !== CareRecord::DRAFT) {
            throw ValidationException::withMessages(['signature' => 'La ficha ya está firmada con la firma del cliente: no se puede cambiar.']);
        }

        $raw = preg_match('/^data:image\/png;base64,([A-Za-z0-9+\/=]+)$/', $validated['signature'], $match) ? base64_decode($match[1], true) : false;
        $size = $raw ? @getimagesizefromstring($raw) : false;

        if (!$raw || !$size || $size['mime'] !== 'image/png' || $size[0] < 50 || $size[1] < 20 || $size[0] > 3000 || $size[1] > 2000) {
            throw ValidationException::withMessages(['signature' => 'No se pudo leer la firma. Bórrala y vuelve a firmar.']);
        }

        self::dropCustomerSignature($record);
        $path = "records/{$record->tenant_id}/signatures/{$record->id}-" . now()->format('YmdHis') . '.png';
        \App\Support\Files::disk()->put($path, $raw);
        $record->forceFill(['customer_signature_path' => $path, 'customer_signed_at' => now()])->save();
        $this->audit($request, 'record.customer_signed', $record);

        return response()->json($this->present($record->fresh(self::RELATIONS), $tenant, $user));
    }

    public function removeCustomerSignature(Request $request, string $careRecord)
    {
        abort_unless(CareRecord::customerSignatureReady(), 503, self::SIGNATURE_NOT_READY);
        $tenant = $this->tenant($request);
        $user = $request->user();
        $record = $this->find($request, $careRecord);
        abort_unless($this->canRead($record, $user), 403, 'Esta ficha es privada: solo la ve quien la escribió.');

        if ($record->status !== CareRecord::DRAFT) {
            throw ValidationException::withMessages(['signature' => 'La ficha ya está firmada: la firma del cliente queda guardada.']);
        }

        if ($record->customer_signature_path) {
            self::dropCustomerSignature($record);
            $record->save();
            $this->audit($request, 'record.customer_signature_removed', $record);
        }

        return response()->json($this->present($record->fresh(self::RELATIONS), $tenant, $user));
    }

    private function pdfPart(CareRecord $record, Tenant $tenant, User $user): array
    {
        $data = $this->present($record, $tenant, $user);
        $professional = $record->professional instanceof Professional ? $record->professional : null;
        $signed = $data['status'] !== CareRecord::DRAFT;

        return [
            'record' => $data,
            'values' => (array) $data['data'],
            'signer' => [
                'image'   => $signed && $professional ? \App\Support\Documents::dataUri(\App\Support\Documents::professionalSignaturePath($professional)) : null,
                'license' => $professional?->license_number,
                'customer_image' => $data['hidden'] ? null : self::customerSignatureImage($record),
            ],
        ];
    }

    public function historyPdf(Request $request, string $customer)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $client = \App\Models\Customer::where('tenant_id', $tenant->id)->findOrFail($customer);
        $own = $this->ownProfessionalId($user);

        $records = CareRecord::where('tenant_id', $tenant->id)
            ->where('customer_id', $client->id)
            ->with(self::RELATIONS)
            ->when($own, fn ($q) => $q->where('professional_id', $own))
            ->when(Access::branchLimit($user), fn ($q, $id) => $q->where('branch_id', $id))
            ->orderBy('created_at')
            ->limit(500)
            ->get();

        $readable = $records->filter(fn (CareRecord $r) => $this->canRead($r, $user))->values();
        abort_if($readable->isEmpty(), 404, $records->isEmpty() ? 'Este cliente aún no tiene fichas.' : 'Las fichas de este cliente son privadas: solo las ve quien las escribió.');

        foreach ($readable as $record) {
            $this->logRead($request, $record, 'pdf');
        }

        $document = self::pdfDocument($tenant);
        $name = \App\Support\Person::name($client);

        \App\Support\Audit::log($request, 'customer.history_downloaded', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'customer',
            'entity_id'    => $client->id,
            'entity_label' => $name,
            'after'        => ['fichas' => $readable->count()],
        ]);

        $html = view('records.history', [
            'items'    => $readable->map(fn (CareRecord $r) => $this->pdfPart($r, $tenant, $user))->all(),
            'hidden'   => $records->count() - $readable->count(),
            'customer' => ['name' => $name, 'code' => $client->code],
            'company'  => $tenant->name,
            'document' => $document,
            'color'    => $document['color'],
            'client'   => $tenant->vocabulary()['client'],
            'pro'      => $tenant->vocabulary()['pro'],
            'dependentLabel' => $tenant->vocabulary()['dependent'],
            'printedAt' => now($this->timezone($tenant))->format('d/m/Y H:i'),
            'printedBy' => \App\Support\Person::name($user),
        ])->render();

        $file = trim(preg_replace('/[^\pL\pN \-]+/u', '', 'Historia ' . $name)) ?: 'Historia';

        return response(\App\Support\Documents::pdf($html), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . \Illuminate\Support\Str::ascii($file) . '.pdf"',
        ]);
    }

    public function forAppointment(Request $request, string $appointment)
    {
        return response()->json($this->context($request, $this->appointment($request, $appointment), true));
    }

    public function refreshTemplate(Request $request, string $appointment)
    {
        $user = $request->user();
        $appointment = $this->appointment($request, $appointment);

        $validated = $request->validate(['data' => 'sometimes|array']);

        DB::transaction(function () use ($user, $appointment, $validated) {
            $record = CareRecord::where('appointment_id', $appointment->id)->lockForUpdate()->first();
            abort_unless($record, 404, 'Esta cita todavía no tiene ficha.');
            abort_unless($this->isOwn($record, $user), 403, 'Esta ficha es privada: solo la cambia quien la escribió.');

            if ($record->status !== CareRecord::DRAFT) {
                throw ValidationException::withMessages(['data' => 'Una ficha firmada conserva los campos con que se llenó. Puedes agregarle una nota.']);
            }

            $template = $this->templateFor($appointment);

            if (!$template) {
                throw ValidationException::withMessages(['data' => 'Este servicio ya no tiene una ficha asignada.']);
            }

            $types = collect($record->template_snapshot ?? [])->pluck('type', 'key');
            $kept = collect($template->fields ?? [])
                ->filter(fn ($field) => $types->get($field['key'] ?? '') === ($field['type'] ?? null))
                ->pluck('key')
                ->all();
            [$values] = RecordFields::values($template->fields ?? [], array_intersect_key($validated['data'] ?? $record->data ?? [], array_flip($kept)));

            if ($record->consent_text !== $template->consent_text) {
                $record->consent_accepted = false;
                $record->consent_accepted_at = null;
                self::dropCustomerSignature($record);
            }

            $record->record_template_id = $template->id;
            $record->template_snapshot = $template->fields ?? [];
            $record->template_name = $template->name;
            $record->consent_text = $template->consent_text;

            if (CareRecord::versionReady()) {
                $record->template_version = (int) $template->version;
            }
            $record->data = $values;

            if ($this->storesRequireConsent($record)) {
                $record->require_consent = (bool) $template->require_consent;
            }

            $record->save();
        });

        return response()->json($this->context($request, $appointment));
    }

    private function templateUpdate(CareRecord $record, Appointment $appointment, User $user): ?array
    {
        if ($record->status !== CareRecord::DRAFT || !$this->isOwn($record, $user)) {
            return null;
        }

        $template = $this->templateFor($appointment);

        if (!$template) {
            return null;
        }

        $same = ($record->template_snapshot ?? []) == ($template->fields ?? [])
            && $record->template_name === $template->name
            && $record->consent_text === $template->consent_text
            && (!$this->storesRequireConsent($record) || (bool) $record->require_consent === (bool) $template->require_consent);

        return $same ? null : [
            'name'            => $template->name,
            'fields'          => $template->fields ?? [],
            'consent_text'    => $template->consent_text,
            'require_consent' => (bool) $template->require_consent,
        ];
    }

    private function storesRequireConsent(CareRecord $record): bool
    {
        return array_key_exists('require_consent', $record->getAttributes());
    }

    private function context(Request $request, Appointment $appointment, bool $logReads = false): array
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $record = CareRecord::where('appointment_id', $appointment->id)->with(self::RELATIONS)->first();
        $template = $record ? null : $this->templateFor($appointment);

        $previous = CareRecord::where('tenant_id', $tenant->id)
            ->where('customer_id', $appointment->customer_id)
            ->when($appointment->customer_dependent_id, fn ($q, $id) => $q->where('customer_dependent_id', $id))
            ->when($record, fn ($q) => $q->where('id', '!=', $record->id))
            ->where('status', '!=', CareRecord::DRAFT)
            ->with(self::RELATIONS)
            ->orderByDesc('signed_at')
            ->limit(5)
            ->get();

        if ($logReads) {
            if ($record) {
                $this->logRead($request, $record, 'appointment');
            }

            foreach ($previous as $old) {
                $this->logRead($request, $old, 'previous');
            }
        }

        return [
            'appointment' => [
                'id'           => $appointment->id,
                'code'         => $appointment->code,
                'status'       => $appointment->status,
                'starts_at'    => $appointment->starts_at->copy()->setTimezone($this->timezone($tenant))->format(self::LOCAL_FORMAT),
                'customer'     => $appointment->customer ? \App\Support\Person::name($appointment->customer) : null,
                'dependent'    => $appointment->dependent?->name,
                'dependent_alert' => trim((string) $appointment->dependent?->getAttribute('alert')) ?: null,
                'service'      => $appointment->service?->name,
                'professional' => $appointment->professional?->display_name,
            ],
            'uses_record' => (bool) ($record || $template),
            'record'      => $record ? $this->withReads($this->present($record, $tenant, $user), $record, $tenant, $user) : null,
            'template'    => $template ? [
                'name'            => $template->name,
                'fields'          => $template->fields ?? [],
                'consent_text'    => $template->consent_text,
                'require_consent' => $template->require_consent,
            ] : null,
            'private_by_default'   => (bool) AppointmentFlow::rule($tenant, 'records.private_to_author') || (bool) ($template?->is_confidential ?? false),
            'required_to_complete' => (bool) AppointmentFlow::rule($tenant, 'records.require_on_complete'),
            'lock_hours'           => (int) AppointmentFlow::rule($tenant, 'records.lock_hours'),
            'previous'             => $previous->map(fn (CareRecord $r) => $this->present($r, $tenant, $user)),
            'template_update'      => $record ? $this->templateUpdate($record, $appointment, $user) : null,
            'template_missing'     => $record && $record->status === CareRecord::DRAFT && !$this->templateFor($appointment),
        ];
    }

    public function save(Request $request, string $appointment)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $appointment = $this->appointment($request, $appointment);

        $validated = $request->validate([
            'data'             => 'present|array',
            'consent_accepted' => 'boolean',
            'sign'             => 'boolean',
            'correction_reason' => 'nullable|string|max:500',
        ]);

        if (in_array($appointment->status, AppointmentFlow::RELEASED, true)) {
            throw ValidationException::withMessages(['data' => 'Una cita cancelada o a la que no asistieron no lleva ficha.']);
        }

        $sign = !empty($validated['sign']);

        $auditAction = null;

        $record = DB::transaction(function () use ($tenant, $user, $appointment, $validated, $sign, &$auditAction) {
            $record = CareRecord::where('appointment_id', $appointment->id)->lockForUpdate()->first();

            if (!$record) {
                $template = $this->templateFor($appointment);

                if (!$template) {
                    throw ValidationException::withMessages(['data' => 'Este servicio no tiene una ficha asignada.']);
                }

                $record = new CareRecord([
                    'tenant_id'             => $tenant->id,
                    'branch_id'             => $appointment->branch_id,
                    'record_template_id'    => $template->id,
                    'template_snapshot'     => $template->fields ?? [],
                    'template_name'         => $template->name,
                    'consent_text'          => $template->consent_text,
                    'customer_id'           => $appointment->customer_id,
                    'customer_dependent_id' => $appointment->customer_dependent_id,
                    'appointment_id'        => $appointment->id,
                    'professional_id'       => $appointment->professional_id,
                    'is_private'            => (bool) AppointmentFlow::rule($tenant, 'records.private_to_author') || (bool) ($template->is_confidential ?? false),
                    'status'                => CareRecord::DRAFT,
                    'created_by'            => $user->id,
                ]);
                $requireConsent = (bool) $template->require_consent;

                if (Schema::hasColumn('care_records', 'require_consent')) {
                    $record->require_consent = $requireConsent;
                }

                if (CareRecord::versionReady()) {
                    $record->template_version = (int) $template->version;
                }
            } else {
                abort_unless($this->isOwn($record, $user), 403, 'Esta ficha es privada: solo la cambia quien la escribió.');

                if ($record->currentStatus() === CareRecord::LOCKED) {
                    throw ValidationException::withMessages(['data' => 'La ficha ya está bloqueada. Puedes agregarle una nota.']);
                }

                $requireConsent = $this->storesRequireConsent($record)
                    ? (bool) $record->require_consent
                    : (bool) RecordTemplate::whereKey($record->record_template_id)->value('require_consent');
            }

            $strict = $sign || $record->status === CareRecord::SIGNED;
            [$values, $errors] = RecordFields::values($record->template_snapshot ?? [], $validated['data'], $strict);

            $consent = !empty($validated['consent_accepted']);

            if ($strict && $requireConsent && $record->consent_text && !$consent) {
                $errors['consent'] = 'Falta marcar la casilla del consentimiento antes de firmar.';
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            $previous = $record->exists ? ($record->data ?? []) : [];
            $previousConsent = (bool) $record->consent_accepted;
            $record->data = $values;

            if ($consent !== (bool) $record->consent_accepted) {
                $record->consent_accepted = $consent;
                $record->consent_accepted_at = $consent ? now() : null;
            }

            if ($record->exists && $record->status === CareRecord::SIGNED && $record->isDirty(['data', 'consent_accepted'])) {
                $auditAction = 'record.corrected';
                $this->keepCorrection($record, $user, $previous, $previousConsent, $validated['correction_reason'] ?? null);
            }

            if ($sign && $record->status === CareRecord::DRAFT) {
                $auditAction = 'record.signed';
                $record->status = CareRecord::SIGNED;
                $record->signed_at = now();
                $record->signed_by = $user->id;
                $record->locked_at = now()->addHours(max(0, (int) AppointmentFlow::rule(\App\Models\Tenant::findOrFail($record->tenant_id), 'records.lock_hours')));
            }

            $record->save();

            if ($record->status === CareRecord::SIGNED) {
                $this->syncRecall($record, $appointment);
            }

            return $record;
        });

        if ($auditAction) {
            $this->audit($request, $auditAction, $record, $appointment);
        }

        return response()->json($this->present($record->fresh(self::RELATIONS), $tenant, $user));
    }

    private function shown(mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '(vacío)';
        }

        if (is_bool($value)) {
            return $value ? 'Sí' : 'No';
        }

        if (is_array($value)) {
            $flat = array_is_list($value) && collect($value)->every(fn ($v) => is_scalar($v)) ? implode(', ', $value) : json_encode($value, JSON_UNESCAPED_UNICODE);

            return mb_strimwidth((string) $flat, 0, 300, '…');
        }

        return mb_strimwidth((string) $value, 0, 300, '…');
    }

    private function keepCorrection(CareRecord $record, User $user, array $before, bool $consentBefore, ?string $reason): void
    {
        $after = $record->data ?? [];
        $lines = [];

        foreach ($record->template_snapshot ?? [] as $field) {
            $key = $field['key'] ?? null;

            if (!$key || ($before[$key] ?? null) == ($after[$key] ?? null)) {
                continue;
            }

            $lines[] = '• ' . ($field['label'] ?? $key) . ': decía «' . $this->shown($before[$key] ?? null) . '» y ahora dice «' . $this->shown($after[$key] ?? null) . '».';
        }

        if ($consentBefore !== (bool) $record->consent_accepted) {
            $lines[] = '• Consentimiento: ' . ($record->consent_accepted ? 'ahora está aceptado.' : 'ya no está aceptado.');
        }

        $reason = trim((string) $reason);

        CareRecordAddendum::create([
            'tenant_id'      => $record->tenant_id,
            'care_record_id' => $record->id,
            'author_user_id' => $user->id,
            'note'           => mb_substr('Corrección de la ficha firmada' . ($reason !== '' ? ". Motivo: {$reason}" : '') . ".
" . implode("
", $lines ?: ['• Sin cambios visibles en los campos.']), 0, 5000),
        ]);
    }

    private function audit(Request $request, string $action, CareRecord $record, ?Appointment $appointment = null): void
    {
        $record->loadMissing('customer');
        $appointment ??= $record->appointment_id ? Appointment::find($record->appointment_id) : null;

        Audit::log($request, $action, [
            'tenant'       => $record->tenant_id,
            'entity_type'  => 'care_record',
            'entity_id'    => $record->id,
            'entity_label' => \App\Support\Person::name($record->customer),
            'branch_id'    => $record->branch_id,
            'after'        => array_filter(['template_name' => $record->template_name, 'appointment_code' => $appointment?->code]),
        ]);
    }

    public function addAddendum(Request $request, string $careRecord)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $record = $this->find($request, $careRecord);

        abort_unless($this->isOwn($record, $user), 403, 'Esta ficha es privada: solo la cambia quien la escribió.');

        $validated = $request->validate(['note' => 'required|string|max:5000'], ['note.required' => 'Escribe la nota.']);

        if ($record->status === CareRecord::DRAFT) {
            throw ValidationException::withMessages(['note' => 'La ficha aún es un borrador: edítala directamente.']);
        }

        CareRecordAddendum::create([
            'tenant_id'      => $tenant->id,
            'care_record_id' => $record->id,
            'author_user_id' => $user->id,
            'note'           => trim($validated['note']),
        ]);
        $this->audit($request, 'record.note_added', $record);

        return response()->json($this->present($record->fresh(self::RELATIONS), $tenant, $user));
    }

    private static ?bool $filesReady = null;

    public static function filesReady(): bool
    {
        return self::$filesReady ??= Schema::hasTable('care_record_files');
    }

    private const FILES_NOT_READY = 'Falta actualizar la base de datos para adjuntar archivos a las fichas: ejecuta php artisan migrate.';

    private function recordFile(CareRecord $record, string $id): CareRecordFile
    {
        return CareRecordFile::where('care_record_id', $record->id)->whereNull('deleted_at')->findOrFail($id);
    }

    public function uploadFile(Request $request, string $careRecord)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        abort_unless(self::filesReady(), 503, self::FILES_NOT_READY);
        $record = $this->find($request, $careRecord);

        abort_unless($this->canRead($record, $user) && $this->isOwn($record, $user), 403, 'Esta ficha es privada: solo le adjunta archivos quien la escribió.');

        $request->validate([
            'file' => 'required|file|max:' . CareRecordFile::MAX_KB . '|mimes:' . implode(',', CareRecordFile::MIMES),
        ], [
            'file.required' => 'Elige el archivo.',
            'file.max'      => 'El archivo pesa más de ' . intdiv(CareRecordFile::MAX_KB, 1024) . ' MB. Usa uno más liviano.',
            'file.mimes'    => 'Solo se adjuntan PDF, fotos (JPG, PNG, WEBP, HEIC) o documentos de Word.',
            'file.uploaded' => 'No se pudo subir el archivo. Intenta de nuevo.',
        ]);

        if (CareRecordFile::where('care_record_id', $record->id)->whereNull('deleted_at')->count() >= CareRecordFile::MAX_PER_RECORD) {
            throw ValidationException::withMessages(['file' => 'Una ficha lleva como máximo ' . CareRecordFile::MAX_PER_RECORD . ' archivos.']);
        }

        $upload = $request->file('file');
        \App\Support\Uploads::assertFile($upload, 'file');
        $path = $upload->store("care-records/{$tenant->id}/{$record->id}", \App\Support\Files::name());

        CareRecordFile::create([
            'tenant_id'      => $tenant->id,
            'care_record_id' => $record->id,
            'file_name'      => mb_substr($upload->getClientOriginalName() ?: 'archivo', 0, 190),
            'mime'           => mb_substr((string) ($upload->getMimeType() ?: 'application/octet-stream'), 0, 100),
            'size'           => (int) $upload->getSize(),
            'path'           => $path,
            'uploaded_by'    => $user->id,
        ]);
        $this->audit($request, 'record.file_added', $record);

        return response()->json($this->present($record->fresh(self::RELATIONS), $tenant, $user), 201);
    }

    public function fileLink(Request $request, string $careRecord, string $recordFile)
    {
        $this->tenant($request);
        abort_unless(self::filesReady(), 503, self::FILES_NOT_READY);
        $record = $this->find($request, $careRecord);
        abort_unless($this->canRead($record, $request->user()), 403, 'Esta ficha es privada: no puedes ver sus archivos.');
        $file = $this->recordFile($record, $recordFile);
        $this->logRead($request, $record, 'file');

        return response()->json([
            'url'        => url(URL::temporarySignedRoute('care-record-files.download', now()->addMinutes(CareRecordFile::LINK_MINUTES), ['recordFile' => $file->id], false)),
            'expires_in' => CareRecordFile::LINK_MINUTES,
        ]);
    }

    public function downloadFile(string $recordFile)
    {
        $file = CareRecordFile::whereNull('deleted_at')->find($recordFile);
        abort_unless($file && \App\Support\Files::disk()->exists($file->path), 404, 'Este archivo ya no está disponible.');

        return \App\Support\Files::disk()->download($file->path, $file->file_name, ['Cache-Control' => 'private, no-store']);
    }

    public function deleteFile(Request $request, string $careRecord, string $recordFile)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        abort_unless(self::filesReady(), 503, self::FILES_NOT_READY);
        $record = $this->find($request, $careRecord);
        $file = $this->recordFile($record, $recordFile);

        if ($record->status !== CareRecord::DRAFT) {
            throw ValidationException::withMessages(['file' => 'La ficha ya está firmada: sus archivos se conservan. Si uno está mal, adjunta el correcto y explícalo en una nota.']);
        }

        abort_unless($file->uploaded_by === $user->id || $user->isTenantAdmin(), 403, 'Solo quien subió el archivo lo puede quitar.');
        $file->update(['deleted_at' => now()]);
        $this->audit($request, 'record.file_removed', $record);

        return response()->json($this->present($record->fresh(self::RELATIONS), $tenant, $user));
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $timezone = $this->timezone($tenant);

        $validated = $request->validate([
            'customer_id' => 'nullable|uuid',
            'customer_dependent_id' => 'nullable|uuid',
            'status'      => 'nullable|in:draft,signed,locked',
            'search'      => 'nullable|string|max:100',
            'from'        => 'nullable|date_format:Y-m-d',
            'to'          => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);

        $own = $this->ownProfessionalId($user);
        $status = $validated['status'] ?? null;

        $records = CareRecord::where('tenant_id', $tenant->id)
            ->with(self::RELATIONS)
            ->when($own, fn ($q) => $q->where('professional_id', $own))
            ->when(Access::branchLimit($user), fn ($q, $id) => $q->where('branch_id', $id))
            ->when($validated['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->when($validated['customer_dependent_id'] ?? null, fn ($q, $id) => $q->where('customer_dependent_id', $id))
            ->when($validated['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', Carbon::parse($from, $timezone)->startOfDay()->toIso8601String()))
            ->when($validated['to'] ?? null, fn ($q, $to) => $q->where('created_at', '<', Carbon::parse($to, $timezone)->addDay()->startOfDay()->toIso8601String()))
            ->when($status === 'draft', fn ($q) => $q->where('status', CareRecord::DRAFT))
            ->when(in_array($status, ['signed', 'locked'], true), fn ($q) => $q->where('status', '!=', CareRecord::DRAFT))
            ->when($validated['search'] ?? null, function ($q, $search) {
                $q->whereHas('customer', function ($q) use ($search) {
                    $q->where(function ($q) use ($search) {
                        Search::contains($q, "coalesce(first_name, '') || ' ' || coalesce(last_name, '')", $search);
                        Search::orContains($q, 'document_number', $search);
                        Search::orContains($q, 'code', $search);
                    });
                });
            })
            ->orderByDesc('created_at')
            ->limit(300)
            ->get();

        return response()->json($records->map(fn (CareRecord $r) => array_diff_key($this->present($r, $tenant, $user), array_flip(['fields', 'data', 'addenda', 'consent_text']))));
    }

    public function show(Request $request, string $careRecord)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $record = $this->find($request, $careRecord);
        $this->logRead($request, $record, 'view');

        return response()->json($this->withReads($this->present($record, $tenant, $user), $record, $tenant, $user));
    }

    public function sheetTemplates(Request $request)
    {
        $tenant = $this->tenant($request);

        return response()->json([
            'templates' => RecordTemplate::where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(['id', 'name', 'description'])
                ->map(fn (RecordTemplate $t) => ['id' => $t->id, 'name' => $t->name, 'description' => $t->description])
                ->values(),
        ]);
    }

    public function storeLoose(Request $request)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $validated = $request->validate([
            'customer_id'           => 'required|uuid',
            'record_template_id'    => 'required|uuid',
            'customer_dependent_id' => 'nullable|uuid',
        ], [
            'customer_id.required'        => 'Elige a quién es la ficha.',
            'record_template_id.required' => 'Elige qué ficha vas a llenar.',
        ]);

        $customer = \App\Models\Customer::visibleTo($user)->findOrFail($validated['customer_id']);
        $template = RecordTemplate::where('tenant_id', $tenant->id)->where('status', 'active')->find($validated['record_template_id']);

        if (!$template) {
            throw ValidationException::withMessages(['record_template_id' => 'Esa plantilla de ficha no existe o está inactiva.']);
        }

        $dependentId = $validated['customer_dependent_id'] ?? null;

        if ($dependentId && !$customer->dependents()->whereKey($dependentId)->exists()) {
            throw ValidationException::withMessages(['customer_dependent_id' => 'Ese dependiente no es de esta persona.']);
        }

        $own = $this->ownProfessionalId($user);
        \App\Support\Access::outOfScopeIf($own === 'none', 'Tu cuenta no está ligada a un profesional: no puede abrir fichas.');
        $professionalId = $own ?: Professional::where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('id');

        $record = new CareRecord([
            'tenant_id'             => $tenant->id,
            'branch_id'             => Access::branchLimit($user) ?? $user->branch_id,
            'record_template_id'    => $template->id,
            'template_snapshot'     => $template->fields ?? [],
            'template_name'         => $template->name,
            'consent_text'          => $template->consent_text,
            'customer_id'           => $customer->id,
            'customer_dependent_id' => $dependentId,
            'appointment_id'        => null,
            'professional_id'       => $professionalId,
            'is_private'            => (bool) AppointmentFlow::rule($tenant, 'records.private_to_author') || (bool) ($template->is_confidential ?? false),
            'status'                => CareRecord::DRAFT,
            'created_by'            => $user->id,
        ]);

        if (Schema::hasColumn('care_records', 'require_consent')) {
            $record->require_consent = (bool) $template->require_consent;
        }

        if (CareRecord::versionReady()) {
            $record->template_version = (int) $template->version;
        }

        $record->save();
        $this->audit($request, 'record.created_without_appointment', $record);

        return response()->json(['id' => $record->id], 201);
    }

    private function looseContext(Request $request, CareRecord $record, bool $logReads = false): array
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $record->loadMissing(self::RELATIONS);

        $previous = CareRecord::where('tenant_id', $tenant->id)
            ->where('customer_id', $record->customer_id)
            ->when($record->customer_dependent_id, fn ($q, $id) => $q->where('customer_dependent_id', $id))
            ->where('id', '!=', $record->id)
            ->where('status', '!=', CareRecord::DRAFT)
            ->with(self::RELATIONS)
            ->orderByDesc('signed_at')
            ->limit(5)
            ->get();

        if ($logReads) {
            $this->logRead($request, $record, 'view');

            foreach ($previous as $old) {
                $this->logRead($request, $old, 'previous');
            }
        }

        return [
            'appointment' => [
                'id'              => null,
                'code'            => null,
                'status'          => null,
                'starts_at'       => $record->created_at->copy()->setTimezone($this->timezone($tenant))->format(self::LOCAL_FORMAT),
                'customer'        => $record->customer ? \App\Support\Person::name($record->customer) : null,
                'dependent'       => $record->dependent?->name,
                'dependent_alert' => trim((string) $record->dependent?->getAttribute('alert')) ?: null,
                'service'         => null,
                'professional'    => $record->professional?->display_name,
            ],
            'uses_record'          => true,
            'record'               => $this->withReads($this->present($record, $tenant, $user), $record, $tenant, $user),
            'template'             => null,
            'private_by_default'   => (bool) $record->is_private,
            'required_to_complete' => false,
            'lock_hours'           => (int) AppointmentFlow::rule($tenant, 'records.lock_hours'),
            'previous'             => $previous->map(fn (CareRecord $r) => $this->present($r, $tenant, $user)),
            'template_update'      => null,
            'template_missing'     => false,
        ];
    }

    public function sheet(Request $request, string $careRecord)
    {
        $record = $this->find($request, $careRecord);
        abort_if($record->appointment_id, 422, 'Esta ficha es de una cita: ábrela desde la cita.');

        return response()->json($this->looseContext($request, $record, true));
    }

    public function saveSheet(Request $request, string $careRecord)
    {
        $user = $request->user();
        $validated = $request->validate([
            'data'              => 'present|array',
            'consent_accepted'  => 'boolean',
            'sign'              => 'boolean',
            'correction_reason' => 'nullable|string|max:500',
        ]);
        $sign = !empty($validated['sign']);
        $auditAction = null;
        $found = $this->find($request, $careRecord);
        abort_if($found->appointment_id, 422, 'Esta ficha es de una cita: ábrela desde la cita.');

        $record = DB::transaction(function () use ($found, $user, $validated, $sign, &$auditAction) {
            $record = CareRecord::whereKey($found->id)->lockForUpdate()->first();
            abort_unless($this->isOwn($record, $user), 403, 'Esta ficha es privada: solo la cambia quien la escribió.');

            if ($record->currentStatus() === CareRecord::LOCKED) {
                throw ValidationException::withMessages(['data' => 'La ficha ya está bloqueada. Puedes agregarle una nota.']);
            }

            $requireConsent = $this->storesRequireConsent($record) ? (bool) $record->require_consent : (bool) RecordTemplate::whereKey($record->record_template_id)->value('require_consent');
            $strict = $sign || $record->status === CareRecord::SIGNED;
            [$values, $errors] = RecordFields::values($record->template_snapshot ?? [], $validated['data'], $strict);
            $consent = !empty($validated['consent_accepted']);

            if ($strict && $requireConsent && $record->consent_text && !$consent) {
                $errors['consent'] = 'Falta marcar la casilla del consentimiento antes de firmar.';
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            $previous = $record->data ?? [];
            $previousConsent = (bool) $record->consent_accepted;
            $record->data = $values;

            if ($consent !== (bool) $record->consent_accepted) {
                $record->consent_accepted = $consent;
                $record->consent_accepted_at = $consent ? now() : null;
            }

            if ($record->status === CareRecord::SIGNED && $record->isDirty(['data', 'consent_accepted'])) {
                $auditAction = 'record.corrected';
                $this->keepCorrection($record, $user, $previous, $previousConsent, $validated['correction_reason'] ?? null);
            }

            if ($sign && $record->status === CareRecord::DRAFT) {
                $auditAction = 'record.signed';
                $record->status = CareRecord::SIGNED;
                $record->signed_at = now();
                $record->signed_by = $user->id;
                $record->locked_at = now()->addHours(max(0, (int) AppointmentFlow::rule(\App\Models\Tenant::findOrFail($record->tenant_id), 'records.lock_hours')));
            }

            $record->save();

            if ($record->status === CareRecord::SIGNED) {
                $this->syncLooseRecall($record);
            }

            return $record;
        });

        if ($auditAction) {
            $this->audit($request, $auditAction, $record);
        }

        return response()->json($this->present($record->fresh(self::RELATIONS), $this->tenant($request), $user));
    }

    private function syncLooseRecall(CareRecord $record): void
    {
        $control = RecordFields::nextControl($record->template_snapshot ?? [], $record->data ?? []);
        $existing = DB::table('recalls')->where('tenant_id', $record->tenant_id)->whereIn('status', ['pending', 'notified'])->where('care_record_id', $record->id)->first();

        if (!$control) {
            if ($existing) {
                DB::table('recalls')->where('id', $existing->id)->delete();
            }

            return;
        }

        $values = ['label' => $control['label'], 'due_date' => $control['date'], 'updated_at' => now()];

        if ($existing) {
            DB::table('recalls')->where('id', $existing->id)->update($values);

            return;
        }

        DB::table('recalls')->insert($values + [
            'tenant_id'             => $record->tenant_id,
            'customer_id'           => $record->customer_id,
            'customer_dependent_id' => $record->customer_dependent_id,
            'care_record_id'        => $record->id,
            'professional_id'       => $record->professional_id,
            'status'                => 'pending',
            'created_at'            => now(),
        ]);
    }

    private function find(Request $request, string $id): CareRecord
    {
        $record = CareRecord::where('tenant_id', $this->tenant($request)->id)->with(self::RELATIONS)->findOrFail($id);

        $own = $this->ownProfessionalId($request->user());
        \App\Support\Access::outOfScopeIf($own && $record->professional_id !== $own, 'Solo puedes ver las fichas de tus propias citas.');
        Access::assertBranch($request->user(), $record->branch_id);

        return $record;
    }

    private function syncRecall(CareRecord $record, Appointment $appointment): void
    {
        $control = RecordFields::nextControl($record->template_snapshot ?? [], $record->data ?? []);
        $existing = DB::table('recalls')
            ->where('tenant_id', $record->tenant_id)
            ->whereIn('status', ['pending', 'notified'])
            ->where(fn ($q) => $q->where('care_record_id', $record->id)
                ->orWhere(fn ($q) => $q->whereNull('care_record_id')->where('source_appointment_id', $appointment->id)))
            ->first();

        if (!$control) {
            if ($existing && $existing->care_record_id) {
                DB::table('recalls')->where('id', $existing->id)->delete();
            }
            return;
        }

        $values = [
            'label'      => $control['label'],
            'due_date'   => $control['date'],
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('recalls')->where('id', $existing->id)->update($values + ['care_record_id' => $record->id]);
            return;
        }

        DB::table('recalls')->insert($values + [
            'tenant_id'             => $record->tenant_id,
            'customer_id'           => $record->customer_id,
            'customer_dependent_id' => $record->customer_dependent_id,
            'care_record_id'        => $record->id,
            'source_appointment_id' => $appointment->id,
            'service_id'            => $appointment->service?->recall_service_id ?? $appointment->service_id,
            'professional_id'       => $record->professional_id,
            'status'                => 'pending',
            'created_at'            => now(),
        ]);
    }

    private function emergencyAccesses(CareRecord $record, callable $local): array
    {
        return AuditEvent::where('entity_id', $record->id)
            ->where('action', self::EMERGENCY_ACTION)
            ->with('actor:id,first_name,last_name')
            ->orderBy('created_at')
            ->get()
            ->map(fn (AuditEvent $event) => [
                'by'     => $event->actor ? \App\Support\Person::name($event->actor) : null,
                'at'     => $local($event->created_at),
                'reason' => $event->after_data['reason'] ?? null,
            ])
            ->all();
    }

    private function timezone(Tenant $tenant): string
    {
        return $tenant->zone();
    }

    private function present(CareRecord $record, Tenant $tenant, User $user): array
    {
        $timezone = $this->timezone($tenant);
        $local = fn (?\Carbon\CarbonInterface $date) => $date?->copy()->setTimezone($timezone)->format(self::LOCAL_FORMAT);
        $status = $record->currentStatus();
        $readable = $this->canRead($record, $user);
        $customer = $record->customer;

        return [
            'id'             => $record->id,
            'status'         => $status,
            'template_name'  => $record->template_name,
            'template_version' => CareRecord::versionReady() ? $record->template_version : null,
            'is_private'     => $record->is_private,
            'hidden'         => !$readable,
            'reading_by_emergency' => $readable && !$this->isOwn($record, $user),
            'can_request_access' => !$readable && $user->allows('records.emergency'),
            'emergency_accesses' => $record->is_private && $readable ? $this->emergencyAccesses($record, $local) : [],
            'can_edit'       => $readable && $status !== CareRecord::LOCKED && $this->isOwn($record, $user),
            'can_add_note'   => $readable && $status !== CareRecord::DRAFT && $this->isOwn($record, $user),
            'shared_with_customer' => CareRecord::sharingReady() && (bool) $record->getAttribute('shared_with_customer'),
            'can_share'      => CareRecord::sharingReady() && $readable && $status !== CareRecord::DRAFT && $this->isOwn($record, $user) && $user->allows('records.edit'),
            'created_at'     => $local($record->created_at),
            'signed_at'      => $local($record->signed_at),
            'locked_at'      => $local($record->locked_at),
            'author'         => $record->author ? \App\Support\Person::name($record->author) : null,
            'professional_id' => $record->professional_id,
            'appointment_id' => $record->appointment_id,
            'appointment'    => $record->appointment ? [
                'code'      => $record->appointment->code,
                'starts_at' => $local($record->appointment->starts_at),
                'service'   => $record->appointment->service?->name,
            ] : null,
            'customer'       => $customer ? ['id' => $customer->id, 'code' => $customer->code, 'name' => \App\Support\Person::name($customer)] : null,
            'dependent'      => $record->dependent ? ['id' => $record->dependent->id, 'name' => $record->dependent->name] : null,
            'professional'   => $record->professional?->display_name,
            'consent_accepted' => $record->consent_accepted,
            'consent_text'   => $readable ? $record->consent_text : null,
            'require_consent' => (bool) $record->require_consent,
            'customer_signed_at' => $readable && CareRecord::customerSignatureReady() && $record->customer_signature_path ? $local($record->customer_signed_at) : null,
            'can_customer_sign' => $readable && CareRecord::customerSignatureReady() && $status !== CareRecord::LOCKED && $user->allows('records.edit') && (!$record->customer_signature_path || $status === CareRecord::DRAFT),
            'fields'         => $readable ? ($record->template_snapshot ?? []) : [],
            'data'           => $readable ? (object) ($record->data ?? []) : (object) [],
            'files_ready'    => self::filesReady(),
            'can_attach'     => $readable && self::filesReady() && $this->isOwn($record, $user) && $user->allows('records.edit'),
            'files'          => $readable && self::filesReady() ? CareRecordFile::where('care_record_id', $record->id)->whereNull('deleted_at')->with('uploader')->orderBy('created_at')->get()->map(fn (CareRecordFile $file) => [
                'id'         => $file->id,
                'name'       => $file->file_name,
                'size'       => $file->size,
                'mime'       => $file->mime,
                'by'         => $file->uploader ? \App\Support\Person::name($file->uploader) : null,
                'at'         => $local($file->created_at),
                'can_delete' => $status === CareRecord::DRAFT && ($file->uploaded_by === $user->id || $user->isTenantAdmin()),
            ])->values() : [],
            'addenda'        => $readable ? $record->addenda->map(fn (CareRecordAddendum $note) => [
                'note' => $note->note,
                'by'   => $note->author ? \App\Support\Person::name($note->author) : null,
                'at'   => $local($note->created_at),
            ]) : [],
        ];
    }
}
