<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class TenantRecords
{
    public const TABLE_BY_PARAM = [
        'appointment'        => 'appointments',
        'automation'         => 'automation_rules',
        'task'               => 'team_tasks',
        'backup'             => 'backups',
        'survey'             => 'surveys',
        'availability_block' => 'availability_blocks',
        'branch'             => 'branches',
        'campaign'           => 'marketing_campaigns',
        'domain'             => 'tenant_domains',
        'careRecord'         => 'care_records',
        'recordFile'         => 'care_record_files',
        'register'           => 'cash_registers',
        'session'            => 'cash_sessions',
        'rule'               => 'commission_rules',
        'complaint'          => 'complaints',
        'coupon'             => 'coupons',
        'customer'           => 'customers',
        'holiday'            => 'holidays',
        'order'              => 'purchase_orders',
        'supplier'           => 'suppliers',
        'transfer'           => 'stock_transfers',
        'giftCard'           => 'gift_cards',
        'message'            => 'customer_messages',
        'notification'       => 'user_notifications',
        'plan'               => 'package_plans',
        'package'            => 'customer_packages',
        'link'               => 'payment_links',
        'voucher'            => 'payment_vouchers',
        'sale'               => 'sales',
        'product'            => 'products',
        'professional'       => 'professionals',
        'quote'              => 'quotes',
        'recall'             => 'recalls',
        'record_template'    => 'record_templates',
        'room'               => 'rooms',
        'schedule'           => 'professional_schedules',
        'service_category'   => 'service_categories',
        'service'            => 'services',
        'role'               => 'roles',
        'user'               => 'users',
        'entry'              => 'waitlist_entries',
        'walkin'             => 'walkin_entries',
        'dependent'          => 'customer_dependents',
        'tag'                => 'customer_tags',
        'note'               => 'customer_notes',
        'specialty'          => 'specialties',
        'status'             => 'statuses',
        'item'               => 'quote_items',
        'invoice'            => 'invoices',
        'conversation'       => 'whatsapp_conversations',
        'webhook'            => 'webhook_endpoints',
        'delivery'           => 'webhook_deliveries',
        'key'                => 'api_keys',
        'feed'               => 'calendar_feeds',
        'ticket'             => 'saas_support_tickets',
        'class'              => 'class_sessions',
        'enrollment'         => 'class_enrollments',
        'membership'         => 'memberships',
        'refundRequest'      => 'refund_requests',
        'export'             => 'data_exports',
        'suppression'        => 'email_suppressions',
        'savedReport'        => 'saved_reports',
        'reportSchedule'     => 'report_schedules',
    ];

    public const TABLE_BY_ROUTE = [
        'api/billing/invoices/{invoice}/receipt'       => ['invoice' => 'subscription_invoices'],
        'api/billing/transfers/{id}/voucher'           => ['id' => 'plan_payments'],
        'api/wallet/topups/{payment}/confirm'          => ['payment' => 'plan_payments'],
        'api/support/tickets/{ticket}/files/{message}' => ['message' => 'saas_support_messages'],
        'api/membership-plans/{plan}'                  => ['plan' => 'membership_plans'],
        'api/availability-blocks/{id}/notify-customers' => ['id' => 'availability_blocks'],
        'api/currency/changes/{change}/undo'           => ['change' => 'currency_changes'],
        'api/currency/rates/{rate}'                    => ['rate' => 'exchange_rates'],
        'api/blog-posts/{post}'                        => ['post' => 'blog_posts'],
        'api/blog-posts/{post}/cover'                  => ['post' => 'blog_posts'],
        'api/work-photos/{photo}'                      => ['photo' => 'work_photos'],
    ];

    private static array $tenanted = [];

    public static function tableFor(string $uri, string $param): ?string
    {
        return self::TABLE_BY_ROUTE[$uri][$param] ?? self::TABLE_BY_PARAM[$param] ?? null;
    }

    public static function foreign(Request $request): bool
    {
        $route = $request->route();
        ['tenant' => $tenantId, 'bypass' => $bypass] = Rls::current();

        if (!$route || !$tenantId || $bypass) {
            return false;
        }

        foreach ($route->parameters() as $param => $value) {
            $table = self::tableFor($route->uri(), (string) $param);

            if (!$table || !is_string($value) || !Str::isUuid($value) || !self::tenanted($table)) {
                continue;
            }

            if (self::ownedByOther($table, $value, $tenantId)) {
                return true;
            }
        }

        return false;
    }

    private static function ownedByOther(string $table, string $id, string $tenantId): bool
    {
        return Rls::bypass(fn () => DB::table($table)
            ->where('id', $id)
            ->whereNotNull('tenant_id')
            ->where('tenant_id', '<>', $tenantId)
            ->exists());
    }

    private static function tenanted(string $table): bool
    {
        return self::$tenanted[$table] ??= Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id');
    }
}
