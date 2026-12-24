<?php

namespace Mapit\Doctor;

/** Tables of the framework and of common packages: an app has them without a model or a migration of its own. */
final class FrameworkTables
{
    public const NAMES = [
        'migrations', 'password_reset_tokens', 'password_resets', 'sessions', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs', 'notifications', 'personal_access_tokens',
        'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions',
        'media', 'activity_log', 'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring',
        'pulse_values', 'pulse_entries', 'pulse_aggregates', 'oauth_access_tokens', 'oauth_auth_codes',
        'oauth_clients', 'oauth_personal_access_clients', 'oauth_refresh_tokens', 'oauth_device_codes',
        'subscriptions', 'subscription_items', 'webhook_calls', 'health_check_result_history_items',
    ];
}
