<?php
/**
 * settings_helpers.php — Settings & Feature Flags Engine
 */
declare(strict_types=1);

/**
 * Phase 0 toggle registry (TG-04/TG-07): metadata for every registered switch, one query per request.
 * Columns category / requires_flag / default_value are added by remediation_v10.sql.
 */
function feature_registry(): array
{
    static $reg = null;
    if ($reg === null) {
        $reg = [];
        try {
            $rows = get_pdo()->query('SELECT feature_key, module_key, requires_module, requires_flag, category, default_value FROM feature_flags')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { // pre-v10 schema
            $rows = get_pdo()->query('SELECT feature_key, module_key, requires_module FROM feature_flags')->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($rows as $r) {
            $reg[$r['feature_key']] = $r;
        }
    }
    return $reg;
}

/** Stored per-company switch rows: feature_key => ['on' => bool, 'value' => ?string]. */
function company_feature_rows(int $company_id): array
{
    static $cache = [];
    if (!isset($cache[$company_id])) {
        $cache[$company_id] = [];
        try {
            $st = get_pdo()->prepare('SELECT feature_key, is_active, custom_value FROM company_features WHERE company_id = ?');
            $st->execute([$company_id]);
        } catch (Throwable $e) {
            $st = get_pdo()->prepare('SELECT feature_key, is_active, NULL AS custom_value FROM company_features WHERE company_id = ?');
            $st->execute([$company_id]);
        }
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cache[$company_id][$r['feature_key']] = ['on' => (int)$r['is_active'] === 1, 'value' => $r['custom_value']];
        }
    }
    return $cache[$company_id];
}

/** Is a module active for a company (works for the session tenant and in Super Admin). */
function company_module_active(int $company_id, string $module_key): bool
{
    static $cache = [];
    if (!isset($cache[$company_id])) {
        $st = get_pdo()->prepare('SELECT module_key FROM company_modules WHERE company_id = ? AND is_active = 1');
        $st->execute([$company_id]);
        $cache[$company_id] = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    }
    return isset($cache[$company_id][$module_key]);
}

/**
 * Feature flag engine. A switch is ON only when its company row is active AND its
 * requires_module is active AND its requires_flag is ON (dependencies can never misfire).
 */
function feature_flag(int $company_id, string $key, int $depth = 0): bool
{
    if ($company_id <= 0 || $depth > 5) {
        return false;
    }
    $rows = company_feature_rows($company_id);
    if (empty($rows[$key]['on'])) {
        return false;
    }
    $meta = feature_registry()[$key] ?? null;
    if ($meta === null) {
        return false;                                  // unregistered (phantom) key is never ON
    }
    if (!empty($meta['module_key']) && !company_module_active($company_id, (string)$meta['module_key'])) {
        return false;
    }
    if (!empty($meta['requires_module']) && !company_module_active($company_id, (string)$meta['requires_module'])) {
        return false;
    }
    if (!empty($meta['requires_flag']) && !feature_flag($company_id, (string)$meta['requires_flag'], $depth + 1)) {
        return false;
    }
    return true;
}

/**
 * v13.7 B0: fixed-point requires_flag pruning over a list of flag keys (pure — no DB).
 * $requires = [child_key => parent_key]. A child survives only while its parent survives, at any depth.
 * Returns [kept_keys, pruned_keys].
 */
function prune_flag_keys(array $keys, array $requires): array
{
    $on = array_fill_keys(array_map('strval', $keys), true);
    $pruned = [];
    for ($pass = 0; $pass < 10; $pass++) {
        $changed = false;
        foreach (array_keys($on) as $k) {
            $parent = $requires[$k] ?? null;
            if ($parent !== null && $parent !== '' && !isset($on[$parent])) {
                unset($on[$k]);
                $pruned[] = $k;
                $changed = true;
            }
        }
        if (!$changed) {
            break;
        }
    }
    return [array_keys($on), $pruned];
}

/**
 * v13.7 B0: persist the requires_flag cascade for one company — any stored child flag whose parent flag is
 * OFF or missing is switched OFF, repeated to a fixed point (multi-level chains). Call inside the caller's
 * transaction. Returns the number of rows switched off.
 */
function enforce_flag_dependencies(PDO $pdo, int $company_id): int
{
    $st = $pdo->prepare(
        'UPDATE company_features cf
           JOIN feature_flags f ON f.feature_key = cf.feature_key AND f.requires_flag IS NOT NULL
           LEFT JOIN company_features p ON p.company_id = cf.company_id AND p.feature_key = f.requires_flag
            SET cf.is_active = 0
          WHERE cf.company_id = ? AND cf.is_active = 1 AND COALESCE(p.is_active, 0) = 0'
    );
    $total = 0;
    for ($pass = 0; $pass < 10; $pass++) {
        $st->execute([$company_id]);
        $n = $st->rowCount();
        $total += $n;
        if ($n === 0) {
            break;
        }
    }
    return $total;
}

/**
 * Value toggles (labels, text settings): company custom_value, else the registry default_value,
 * else $default. Returns $default when the switch itself is OFF.
 */
function feature_value(int $company_id, string $key, $default = null)
{
    if (!feature_flag($company_id, $key)) {
        return $default;
    }
    $row = company_feature_rows($company_id)[$key] ?? [];
    if (isset($row['value']) && $row['value'] !== '') {
        return $row['value'];
    }
    $def = feature_registry()[$key]['default_value'] ?? null;
    return ($def !== null && $def !== '') ? $def : $default;
}

/**
 * v8 Tax/Discount decoupling — ONE definition used by every transactional
 * sales & purchase form (UI) and controller (server).
 * Product master ignores these: product-level default profiles are always shown and saved.
 * Historical reversals (PO receipt, invoice void, returns) honour amounts stored on the
 * source document and never consult these flags.
 */
function tax_ui_enabled(int $company_id): bool
{
    $mod = function_exists('module_active') ? module_active('tax_discount')
         : in_array('tax_discount', $_SESSION['active_modules'] ?? [], true);
    return $mod && feature_flag($company_id, 'tax_columns_ui');
}

function discount_ui_enabled(int $company_id): bool
{
    $mod = function_exists('module_active') ? module_active('tax_discount')
         : in_array('tax_discount', $_SESSION['active_modules'] ?? [], true);
    return $mod && feature_flag($company_id, 'discount_columns_ui');
}
