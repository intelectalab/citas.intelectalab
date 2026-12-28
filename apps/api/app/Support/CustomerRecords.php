<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;

class CustomerRecords
{
    public const FILLABLE_FROM_DUPLICATE = ['type_document_id', 'document_number', 'email', 'phone', 'birth_date', 'biological_sex', 'blood_type', 'address', 'district', 'department', 'postal_code', 'emergency_contact_name', 'emergency_contact_phone', 'medical_notes'];

    private const PERSONAL = ['document_number', 'type_document_id', 'email', 'phone', 'birth_date', 'biological_sex', 'blood_type', 'address', 'district', 'department', 'postal_code', 'emergency_contact_name', 'emergency_contact_phone', 'medical_notes'];

    public static function normalizedDocument(?string $value): string
    {
        return mb_strtoupper(preg_replace('/[\s.-]+/', '', trim((string) $value)) ?? '');
    }

    public static function duplicateByDocument(string $tenantId, ?string $document, ?string $exceptId = null): ?Customer
    {
        $normalized = self::normalizedDocument($document);

        if ($normalized === '') {
            return null;
        }

        return Customer::where('tenant_id', $tenantId)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->whereRaw("upper(regexp_replace(coalesce(document_number, ''), '[\\s.-]', '', 'g')) = ?", [$normalized])
            ->first();
    }

    private static function references(): array
    {
        $rows = DB::select("select table_name, column_name from information_schema.columns where table_schema = 'public' and column_name in ('customer_id', 'actor_customer_id') and table_name not in ('customers', 'audit_events')");

        return array_map(fn ($row) => [$row->table_name, $row->column_name], $rows);
    }

    public static function merge(Customer $keep, Customer $duplicate): array
    {
        $moved = [];

        DB::table('customer_consents')->where('customer_id', $keep->id)->where('granted', true)->whereIn('channel', Promotions::CONSENTS)
            ->whereIn('channel', DB::table('customer_consents')->where('customer_id', $duplicate->id)->where('granted', false)->whereNotNull('revoked_at')->select('channel'))
            ->update(['granted' => false, 'revoked_at' => now(), 'source' => 'merged', 'updated_at' => now()]);

        DB::table('customer_consents')->where('customer_id', $duplicate->id)
            ->whereIn('channel', DB::table('customer_consents')->where('customer_id', $keep->id)->select('channel'))
            ->delete();

        DB::table('customer_tag_assignments')->where('customer_id', $duplicate->id)
            ->whereIn('customer_tag_id', DB::table('customer_tag_assignments')->where('customer_id', $keep->id)->select('customer_tag_id'))
            ->delete();

        DB::table('marketing_campaign_recipients')->where('customer_id', $duplicate->id)
            ->whereIn('marketing_campaign_id', DB::table('marketing_campaign_recipients')->where('customer_id', $keep->id)->select('marketing_campaign_id'))
            ->delete();

        foreach (self::references() as [$table, $column]) {
            $count = DB::table($table)->where($column, $duplicate->id)->update([$column => $keep->id]);

            if ($count > 0) {
                $moved[$table] = ($moved[$table] ?? 0) + $count;
            }
        }

        $fill = [];

        foreach (self::FILLABLE_FROM_DUPLICATE as $field) {
            if (($keep->{$field} === null || $keep->{$field} === '') && $duplicate->{$field} !== null && $duplicate->{$field} !== '') {
                $fill[$field] = $duplicate->{$field};
            }
        }

        if ($fill) {
            $keep->forceFill($fill)->save();
        }

        $duplicate->tokens()->delete();
        $duplicate->forceFill(['email' => null, 'password_hash' => null, 'merged_into_id' => $keep->id])->save();
        $duplicate->delete();

        CustomerStages::refreshFor($keep->tenant_id, $keep->id);

        return ['moved' => $moved, 'filled' => array_keys($fill)];
    }

    public static function anonymize(Customer $customer, bool $record = true): void
    {
        if ($record) {
            self::recordErasure($customer);
        }

        $values = array_fill_keys(self::PERSONAL, null);

        $customer->forceFill($values + [
            'first_name'    => 'Cliente',
            'last_name'     => 'anónimo ' . $customer->code,
            'password_hash' => null,
            'anonymized_at' => now(),
        ])->save();

        $customer->tokens()->delete();

        DB::table('customer_consents')->where('customer_id', $customer->id)->update(['granted' => false, 'revoked_at' => now(), 'source' => 'anonymized', 'updated_at' => now()]);
        DB::table('customer_dependents')->where('customer_id', $customer->id)->update(['name' => 'Anónimo', 'notes' => null, 'breed' => null, 'birth_date' => null, 'alert' => null]);

        foreach (['waitlist_entries' => 'notes', 'walkin_entries' => 'notes', 'messages' => 'to_address'] as $table => $column) {
            DB::table($table)->where('customer_id', $customer->id)->update([$column => null]);
        }

        self::erasePersonalTrail($customer);
    }

    public static function recordErasure(Customer $customer): void
    {
        $exists = DB::table('data_erasures')->where('tenant_id', $customer->tenant_id)->where('table_name', 'customers')->where('row_id', $customer->id)->exists();

        if (!$exists) {
            DB::table('data_erasures')->insert(['tenant_id' => $customer->tenant_id, 'table_name' => 'customers', 'row_id' => $customer->id, 'created_at' => now()]);
        }
    }

    private const ERASED = '(contenido borrado por supresión de datos personales)';

    private static function erasePersonalTrail(Customer $customer): void
    {
        $id = $customer->id;

        DB::table('customer_notes')->where('customer_id', $id)->delete();
        DB::table('recalls')->where('customer_id', $id)->delete();

        $nullable = [
            'appointments'           => ['notes', 'cancel_reason'],
            'quotes'                 => ['notes'],
            'class_enrollments'      => ['notes'],
            'payment_links'          => ['notes'],
            'customer_consent_events' => ['ip_address'],
            'messages'               => ['to_name', 'subject', 'meta'],
            'customer_messages'      => ['subject'],
        ];

        foreach ($nullable as $table => $columns) {
            DB::table($table)->where('customer_id', $id)->update(array_fill_keys($columns, null));
        }

        foreach (['messages', 'customer_messages'] as $table) {
            DB::table($table)->where('customer_id', $id)->update(['body' => self::ERASED]);
        }

        DB::table('gift_cards')->where('recipient_customer_id', $id)->update(['recipient_name' => null, 'recipient_email' => null]);
        $bought = DB::table('gift_cards')->where('purchaser_customer_id', $id)->where('origin', 'online')->pluck('id');
        DB::table('gift_cards')->whereIn('id', $bought)->update(['sender_name' => null, 'message' => null]);
        DB::table('messages')->where('entity_type', 'gift_card')->whereIn('entity_id', $bought)->update(['subject' => null, 'body' => self::ERASED]);

        foreach (DB::table('surveys')->where('customer_id', $id)->whereNotNull('photo_path')->get(['id']) as $survey) {
            ReviewPhoto::remove((string) $customer->tenant_id, $survey);
        }

        WorkPhotos::forgetCustomer($id);

        $conversations = DB::table('whatsapp_conversations')->where('customer_id', $id)->pluck('id');

        if ($conversations->isNotEmpty()) {
            DB::table('whatsapp_conversations')->whereIn('id', $conversations)->update(['phone' => null, 'contact_name' => null, 'email' => null, 'subject' => null, 'external_id' => null, 'source_detail' => null, 'handoff_reason' => null, 'handoff_summary' => null]);
            DB::table('conversation_notes')->whereIn('conversation_id', $conversations)->where('kind', 'note')->update(['body' => self::ERASED]);

            foreach (DB::table('whatsapp_messages')->whereIn('conversation_id', $conversations)->whereNotNull('media_path')->pluck('media_path') as $path) {
                Files::disk()->delete($path);
            }

            DB::table('whatsapp_messages')->whereIn('conversation_id', $conversations)->update(['body' => self::ERASED, 'media_path' => null, 'media_mime' => null, 'media_name' => null]);
            DB::table('assistant_logs')->whereIn('conversation_id', $conversations)->update(['question' => null, 'reply' => null]);
        }
    }
}
