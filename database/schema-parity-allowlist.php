<?php

declare(strict_types=1);

/*
 * The accepted differences between the MariaDB schema (the one production runs)
 * and the PostgreSQL schema. Each key is a line that `php artisan db:schema-parity`
 * prints, and each value says why the difference is accepted. The check fails when
 * a new difference appears and when a line here no longer matches one.
 */
return [
    'column account_balances.asset_code: nullable yes on mariadb, no on pgsql'                        => 'The MariaDB branch of 2025_08_14_093523 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column assets.type: nullable yes on mariadb, no on pgsql'                                        => 'The MariaDB branch of 2025_06_17_083000 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column basket_components.asset_code: nullable yes on mariadb, no on pgsql'                       => 'The MariaDB branch of 2025_08_14_093523 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column basket_performances.basket_asset_code: nullable yes on mariadb, no on pgsql'              => 'The MariaDB branch of 2025_08_14_072230 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column basket_values.basket_asset_code: nullable yes on mariadb, no on pgsql'                    => 'The MariaDB branch of 2025_08_14_072230 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column blockchain_address_transactions.address_uuid: type string(255) on mariadb, uuid on pgsql' => 'PostgreSQL cannot join text with an identifier, so the column has the type of the column it refers to.',
    'column cardholders.email: type string(255) on mariadb, citext on pgsql'                          => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column cgo_investments.email: type string(255) on mariadb, citext on pgsql'                      => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column cgo_investments.status: nullable yes on mariadb, no on pgsql'                             => 'The MariaDB branch of 2025_07_03_212848 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column cgo_notifications.email: type string(255) on mariadb, citext on pgsql'                    => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column component_performances.asset_code: nullable yes on mariadb, no on pgsql'                  => 'The MariaDB branch of 2025_08_14_093523 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column contact_submissions.email: type string(255) on mariadb, citext on pgsql'                  => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column custodian_transfers.asset_code: nullable yes on mariadb, no on pgsql'                     => 'The MariaDB branch of 2025_08_14_093523 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column exchange_rates.from_asset_code: nullable yes on mariadb, no on pgsql'                     => 'The MariaDB branch of 2025_08_14_093523 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column exchange_rates.to_asset_code: nullable yes on mariadb, no on pgsql'                       => 'The MariaDB branch of 2025_08_14_093523 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column iap_subscriptions.active_user_id: only on mariadb'                                        => 'One live store subscription per user: a generated column with a unique key on MariaDB, a partial unique index on PostgreSQL.',
    'column investor_inquiries.email: type string(255) on mariadb, citext on pgsql'                   => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column password_reset_tokens.email: type string(255) on mariadb, citext on pgsql'                => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column pulse_aggregates.key_hash: nullable yes on mariadb, no on pgsql'                          => 'Laravel Pulse computes this column from a required one, so it is never empty on either database.',
    'column pulse_aggregates.key_hash: type binary on mariadb, uuid on pgsql'                         => 'Laravel Pulse builds its key hash in the form each database supports.',
    'column pulse_entries.key_hash: nullable yes on mariadb, no on pgsql'                             => 'Laravel Pulse computes this column from a required one, so it is never empty on either database.',
    'column pulse_entries.key_hash: type binary on mariadb, uuid on pgsql'                            => 'Laravel Pulse builds its key hash in the form each database supports.',
    'column pulse_values.key_hash: nullable yes on mariadb, no on pgsql'                              => 'Laravel Pulse computes this column from a required one, so it is never empty on either database.',
    'column pulse_values.key_hash: type binary on mariadb, uuid on pgsql'                             => 'Laravel Pulse builds its key hash in the form each database supports.',
    'column referral_codes.code: type string(8) on mariadb, citext on pgsql'                          => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column security_audit_log.ip_address: type string(45) on mariadb, inet on pgsql'                 => 'Laravel stores an IP address in the native type on PostgreSQL.',
    'column settlements.asset_code: nullable yes on mariadb, no on pgsql'                             => 'The MariaDB branch of 2025_08_14_093523 dropped NOT NULL by accident. PostgreSQL keeps it.',
    'column subscribers.email: type string(255) on mariadb, citext on pgsql'                          => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column team_invitations.email: type string(255) on mariadb, citext on pgsql'                     => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column user_invitations.email: type string(255) on mariadb, citext on pgsql'                     => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column user_profiles.email: type string(255) on mariadb, citext on pgsql'                        => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column users.email: type string(255) on mariadb, citext on pgsql'                                => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'column users.referral_code: type string(8) on mariadb, citext on pgsql'                          => 'MariaDB ignores letter case in every text column. PostgreSQL does so in a citext column.',
    'index iap_subscriptions unique(active_user_id): only on mariadb'                                 => 'One live store subscription per user: a generated column with a unique key on MariaDB, a partial unique index on PostgreSQL.',
    'index iap_subscriptions unique(user_id): only on pgsql'                                          => 'One live store subscription per user: a generated column with a unique key on MariaDB, a partial unique index on PostgreSQL.',
];
