<?php

namespace App\Services;

/**
 * Classifies a CDR row into the same seven "Resultado" buckets used by the
 * legacy FusionPBX XML CDR statistics page.
 *
 * The SQL is intentionally portable between PostgreSQL and SQLite. The child
 * leg lookup deliberately has no domain, period, direction or filter scope:
 * it only answers whether the same bridge has another answered leg.
 */
final class CallResultClassifier
{
    public const ANSWERED = 'answered';
    public const CANCELLED = 'cancelled';
    public const ABANDONED = 'abandoned';
    public const NOT_ANSWERED = 'not_answered';
    public const FLOW_CLOSED = 'flow_closed';
    public const TECHNICAL_FAILURE = 'technical_failure';
    public const OTHER = 'other';

    public const REASON_IVR_ABANDONED = 'ivr_abandoned';
    public const REASON_ANNOUNCEMENT = 'announcement';
    public const REASON_VOICEMAIL = 'voicemail';
    public const REASON_PICKUP = 'pickup';
    public const REASON_BUSY = 'busy';
    public const REASON_EXTERNAL_NOT_COMPLETED = 'external_not_completed';
    public const REASON_NO_DESTINATION = 'no_destination';
    public const REASON_UNIDENTIFIED = 'unidentified';

    public const REASONS = [
        self::REASON_IVR_ABANDONED,
        self::REASON_ANNOUNCEMENT,
        self::REASON_VOICEMAIL,
        self::REASON_PICKUP,
        self::REASON_BUSY,
        self::REASON_EXTERNAL_NOT_COMPLETED,
        self::REASON_NO_DESTINATION,
        self::REASON_UNIDENTIFIED,
    ];

    public const RESULTS = [
        self::ANSWERED,
        self::CANCELLED,
        self::ABANDONED,
        self::NOT_ANSWERED,
        self::FLOW_CLOSED,
        self::TECHNICAL_FAILURE,
        self::OTHER,
    ];

    public const TECHNICAL_FAILURE_CAUSES = [
        'EXCHANGE_ROUTING_ERROR',
        'NETWORK_OUT_OF_ORDER',
        'NORMAL_TEMPORARY_FAILURE',
        'NO_ROUTE_DESTINATION',
        'DESTINATION_OUT_OF_ORDER',
        'RECOVERY_ON_TIMER_EXPIRE',
        'NORMAL_CIRCUIT_CONGESTION',
        'SWITCH_CONGESTION',
        'GATEWAY_DOWN',
        'INVALID_GATEWAY',
        'INVALID_NUMBER_FORMAT',
    ];

    public static function sql(string $alias = 'v_xml_cdr'): string
    {
        $hasBridge = self::hasBridgeSql($alias);
        $hasNoBridge = self::hasNoBridgeSql($alias);
        $childAnswered = 'EXISTS (SELECT 1 FROM v_xml_cdr AS result_child'
            ." WHERE result_child.bridge_uuid = {$alias}.bridge_uuid"
            ." AND result_child.xml_cdr_uuid <> {$alias}.xml_cdr_uuid"
            // Must repeat the partial index predicate so PostgreSQL can use v_xml_cdr_bridge_uuid_idx.
            ." AND result_child.bridge_uuid IS NOT NULL AND result_child.bridge_uuid <> ''"
            .' AND result_child.billsec > 0)';
        $causes = implode(', ', array_map(
            static fn (string $cause): string => "'".$cause."'",
            self::TECHNICAL_FAILURE_CAUSES
        ));

        return "CASE
            WHEN (({$hasBridge}) AND {$alias}.billsec > 0) OR (({$hasBridge}) AND {$childAnswered}) THEN '".self::ANSWERED."'
            WHEN {$alias}.hangup_cause = 'ORIGINATOR_CANCEL' AND {$alias}.sip_hangup_disposition = 'recv_cancel' AND COALESCE({$alias}.end_epoch - {$alias}.start_epoch, 0) <= 1 THEN '".self::CANCELLED."'
            WHEN {$alias}.hangup_cause = 'ORIGINATOR_CANCEL' AND {$alias}.sip_hangup_disposition = 'recv_cancel' AND COALESCE({$alias}.end_epoch - {$alias}.start_epoch, 0) > 1 THEN '".self::ABANDONED."'
            WHEN {$alias}.missed_call = true AND {$hasNoBridge} AND {$alias}.sip_hangup_disposition = 'recv_bye' THEN '".self::ABANDONED."'
            WHEN {$alias}.hangup_cause IN ({$causes}) THEN '".self::TECHNICAL_FAILURE."'
            WHEN {$alias}.ring_group_uuid IS NOT NULL AND {$alias}.missed_call = true AND {$hasNoBridge} AND {$alias}.sip_hangup_disposition = 'send_bye' THEN '".self::NOT_ANSWERED."'
            WHEN {$alias}.ring_group_uuid IS NOT NULL AND {$hasNoBridge} AND {$alias}.sip_hangup_disposition = 'send_refuse' THEN '".self::FLOW_CLOSED."'
            ELSE '".self::OTHER."' END";
    }

    /**
     * Explains why an OTHER row stayed in "Outras / Revisar".
     *
     * Rules are ordered by precedence and apply only to rows already classified
     * as OTHER. Portable between PostgreSQL and SQLite.
     */
    public static function reasonSql(string $alias = 'v_xml_cdr'): string
    {
        return "CASE
            WHEN {$alias}.last_app IN ('ivr', 'sleep') AND {$alias}.sip_hangup_disposition = 'recv_bye' THEN '".self::REASON_IVR_ABANDONED."'
            WHEN ({$alias}.last_app = 'lua' AND {$alias}.last_arg LIKE 'streamfile.lua %') OR {$alias}.last_app = 'playback' THEN '".self::REASON_ANNOUNCEMENT."'
            WHEN {$alias}.last_app = 'lua' AND {$alias}.last_arg LIKE 'app.lua voicemail%' THEN '".self::REASON_VOICEMAIL."'
            WHEN {$alias}.last_app = 'lua' AND ({$alias}.last_arg LIKE 'intercept.lua%' OR {$alias}.last_arg LIKE 'intercept_group.lua%') THEN '".self::REASON_PICKUP."'
            WHEN {$alias}.hangup_cause = 'USER_BUSY' THEN '".self::REASON_BUSY."'
            WHEN {$alias}.direction = 'outbound' AND {$alias}.last_app = 'bridge' AND COALESCE({$alias}.billsec, 0) = 0 THEN '".self::REASON_EXTERNAL_NOT_COMPLETED."'
            WHEN {$alias}.sip_hangup_disposition = 'send_refuse' AND COALESCE({$alias}.billsec, 0) = 0 AND {$alias}.last_app = 'eval' AND {$alias}.last_arg = 'not_secure' THEN '".self::REASON_NO_DESTINATION."'
            ELSE '".self::REASON_UNIDENTIFIED."' END";
    }

    private static function hasBridgeSql(string $alias): string
    {
        return "{$alias}.bridge_uuid IS NOT NULL AND {$alias}.bridge_uuid <> ''";
    }

    private static function hasNoBridgeSql(string $alias): string
    {
        return "({$alias}.bridge_uuid IS NULL OR {$alias}.bridge_uuid = '')";
    }
}
