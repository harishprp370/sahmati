<?php

namespace Sahmati\Laravel\Support;

/**
 * Validates Sahmati config against spec v0.1 (spec/config.md, spec/behaviour.md).
 */
class ConfigValidator
{
    private const LEGITIMATE_USES = [
        'voluntary', 'state_benefit', 'state_function', 'legal_obligation', 'court_order',
        'medical_emergency', 'public_health', 'disaster', 'employment',
    ];

    /** @return list<string> */
    public function validate(array $config): array
    {
        $errors = [];

        if (blank($config['contact'] ?? null)) {
            $errors[] = 'contact is required (Rule 9).';
        }
        foreach (['withdraw', 'rights'] as $url) {
            if (blank($config['urls'][$url] ?? null)) {
                $errors[] = "urls.{$url} is required (Rule 3(c)).";
            }
        }

        foreach ($config['purposes'] ?? [] as $key => $purpose) {
            if (! preg_match('/^[a-z][a-z0-9_]*$/', (string) $key)) {
                $errors[] = "purposes.{$key}: key must be lowercase letters, digits or underscores.";
            }
            if (blank($purpose['name'] ?? null)) {
                $errors[] = "purposes.{$key}.name is required.";
            }
            if (blank($purpose['description'] ?? null)) {
                $errors[] = "purposes.{$key}.description is required (Rule 3(b)(ii)).";
            }
            if (empty($purpose['data_items'] ?? [])) {
                $errors[] = "purposes.{$key}.data_items needs at least one item (P-2, Rule 3(b)(i)).";
            }
            $exemption = $purpose['child_exemption'] ?? null;
            if ($exemption !== null && ! preg_match('/fourth schedule/i', (string) $exemption)) {
                $errors[] = "purposes.{$key}.child_exemption must name the Fourth Schedule entry that exempts it, e.g. \"Fourth Schedule, Part A, item 4\" (Rule 12).";
            }
            $retention = $purpose['retention_days'] ?? null;
            if ($retention !== null && (! self::whole($retention) || $retention < 0)) {
                $errors[] = "purposes.{$key}.retention_days must be a whole number of days, 0 or more.";
            }

            $basis = $purpose['basis'] ?? null;
            $use = $purpose['legitimate_use'] ?? null;
            if (! in_array($basis, ['consent', 'legitimate_use'], true)) {
                $errors[] = "purposes.{$key}.basis must be 'consent' or 'legitimate_use' (s.4).";
            } elseif ($basis === 'legitimate_use' && ! in_array($use, self::LEGITIMATE_USES, true)) {
                $errors[] = "purposes.{$key}.legitimate_use must be one of: ".implode(', ', self::LEGITIMATE_USES).' (P-1, s.7).';
            } elseif ($basis === 'consent' && $use !== null) {
                $errors[] = "purposes.{$key}.legitimate_use must not be set for consent-based purposes (P-1).";
            }
        }

        foreach ($config['processors'] ?? [] as $key => $processor) {
            foreach ($processor['purposes'] ?? [] as $p) {
                if (! array_key_exists($p, $config['purposes'] ?? [])) {
                    $errors[] = "processors.{$key}: unknown purpose '{$p}'.";
                }
            }
            $notify = $processor['notify'] ?? null;
            if ($notify !== null) {
                if (! is_array($notify) || isset($notify['webhook']) === isset($notify['class'])) {
                    $errors[] = "processors.{$key}.notify needs exactly one of webhook or class.";
                } elseif (isset($notify['webhook']) && ! preg_match('#^https://\S+$#', (string) $notify['webhook'])
                    && ! preg_match('#^http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(/\S*)?$#', (string) $notify['webhook'])) {
                    $errors[] = "processors.{$key}.notify.webhook must be an https:// URL (it carries personal data).";
                } elseif (isset($notify['webhook']) && empty($notify['secret'])) {
                    $errors[] = "processors.{$key}.notify.secret is required: unsigned webhooks can be forged.";
                }
                if (is_array($notify) && isset($notify['timeout']) && ! (is_numeric($notify['timeout']) && $notify['timeout'] > 0)) {
                    $errors[] = "processors.{$key}.notify.timeout must be a positive number of seconds.";
                }
            }
        }

        $days = $config['requests']['response_days'] ?? 30;
        if (! self::whole($days) || $days < 1 || $days > 90) {
            $errors[] = 'requests.response_days must be between 1 and 90 (R-1, Rule 14(3)).';
        }

        $exportDays = $config['requests']['export_days'] ?? 30;
        if (! self::whole($exportDays) || $exportDays < 1) {
            $errors[] = 'requests.export_days must be a whole number of days, at least 1.';
        }
        $prune = $config['retention']['prune_after_days'] ?? null;
        if ($prune !== null && (! self::whole($prune) || $prune < max(365, (int) ($config['retention']['log_hold_days'] ?? 365)))) {
            $errors[] = 'retention.prune_after_days must be empty or a whole number of days, at least retention.log_hold_days (Rule 8(3)).';
        }

        if (($config['retention']['log_hold_days'] ?? 365) < 365) {
            $errors[] = 'retention.log_hold_days must be at least 365 (Rule 8(3)).';
        }
        if (($config['retention']['inactivity']['notice_hours'] ?? 48) < 48) {
            $errors[] = 'retention.inactivity.notice_hours must be at least 48 (Rule 8(2)).';
        }

        if (! $this->isDate($config['retention']['rules_commencement'] ?? '2027-05-13')) {
            $errors[] = 'retention.rules_commencement must be a date like 2027-05-13.';
        }
        $period = $config['retention']['inactivity']['period_days'] ?? 1095;
        if (! self::whole($period) || $period < 1) {
            $errors[] = 'retention.inactivity.period_days must be a whole number of days, at least 1.';
        }
        $prefix = $config['table_prefix'] ?? 'sahmati_';
        if (! is_string($prefix) || ! preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            $errors[] = 'table_prefix may only contain letters, digits and underscores.';
        }

        $hours = $config['breach']['report_hours'] ?? 72;
        if ($hours < 1 || $hours > 72) {
            $errors[] = 'breach.report_hours must be between 1 and 72 (Rule 7(2)(b)).';
        }

        if (! in_array($config['consent']['on_failure'] ?? 'closed', ['closed', 'cache', 'open'], true)) {
            $errors[] = "consent.on_failure must be 'closed', 'cache' or 'open'.";
        }
        if (! in_array($config['erasure']['mode'] ?? 'anonymise', ['anonymise', 'delete'], true)) {
            $errors[] = "erasure.mode must be 'anonymise' or 'delete'.";
        }

        $age = $config['children']['age_threshold'] ?? 18;
        if ($age < 1 || $age > 18) {
            $errors[] = 'children.age_threshold must be between 1 and 18 (s.2(f), s.9(5)).';
        }

        return $errors;
    }

    /** A real calendar date in YYYY-MM-DD form. */
    private function isDate(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** A whole number, also as the string env() returns ('30'). */
    private static function whole(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/\A\d+\z/', $value) === 1);
    }
}
