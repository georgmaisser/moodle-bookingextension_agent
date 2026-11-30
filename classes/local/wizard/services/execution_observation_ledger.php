<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Persistent execution observation ledger for cross-step planner context.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace bookingextension_agent\local\wizard\services;

use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\result_payload_summarizer;

/**
 * Stores canonical skill observations from all execution sources.
 */
/**
 * Semantic definition:
 *   completed_observations = authoritative observed domain outcome.
 *   Each entry represents what the system VERIFIED happened after skill execution
 *   (e.g. "Trainer persisted in DB", "Booking option created with id=42").
 *   Observations are the highest-trust evidence tier for final synthesis.
 *   Source-of-truth hierarchy: observations > completed_commands > assistant narrative.
 */
class execution_observation_ledger {
    /**
     * Signature normalization preset: drop noise keys and ksort (top level and nested maps)
     * for an order-stable dedupe signature; values are kept verbatim (audit 03-F03).
     */
    private const SIGNATURE_OPTS = [
        'dropkeys' => ['confirmed', 'outputlang', 'lang', 'user_lang', 'sessiontoken', 'sesskey'],
        'ksort' => true,
    ];

    /** Metadata key for persisted execution observations. */
    private const META_KEY = '_execution_observations_v1';

    /** Maximum number of persisted observation entries per thread. */
    private const MAX_ENTRIES = 100;

    /**
     * Result key by which a skill declares the objects its step created, updated or deleted
     * (Wunderbyte-GmbH/Wunderbyte-GmbH#2898): a list of groups ['type' => '<component>:<kind>', 'action' => one of
     * TOUCHED_ACTIONS, 'ids' => positive ints]. The type is opaque to the engine. The declaration is kept in the
     * ledger only; it is no part of the results that go to the client or into a prompt.
     */
    public const RESULT_TOUCHED_OBJECTS = 'touched_objects';

    /** The actions a declaration of touched objects may name. */
    public const TOUCHED_ACTIONS = ['created', 'updated', 'deleted'];

    /** Maximum number of object ids kept per result; a longer declaration is cut and marked incomplete. */
    public const MAX_TOUCHED_IDS = 500;

    /** @var conversation_store */
    private conversation_store $store;

    /**
     * Constructor.
     *
     * @param conversation_store $store
     */
    public function __construct(conversation_store $store) {
        $this->store = $store;
    }

    /**
     * Append canonical observation entries derived from execution results.
     *
     * @param int $threadid
     * @param mixed[] $results
     * @param array $meta
     * @return void
     */
    public function append_from_results(int $threadid, array $results, array $meta = []): void {
        if ($threadid <= 0 || empty($results)) {
            return;
        }

        $entries = $this->read_entries($threadid);
        $commands = is_array($meta['commands'] ?? null) ? (array)$meta['commands'] : [];
        $queueitemids = array_values(array_map('strval', (array)($meta['queue_item_ids'] ?? [])));
        $runid = max(0, (int)($meta['run_id'] ?? 0));
        $source = trim((string)($meta['source'] ?? 'unknown'));
        if ($source === '') {
            $source = 'unknown';
        }
        $touched = is_array($meta[self::RESULT_TOUCHED_OBJECTS] ?? null) ? (array)$meta[self::RESULT_TOUCHED_OBJECTS] : [];
        $now = time();

        foreach ($results as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $observationfull = trim((string)($entry['observation_full'] ?? ''));
            $observationcanonical = $observationfull;
            if ($observationcanonical === '') {
                $observationcanonical = trim((string)result_payload_summarizer::describe_result_for_state($entry));
            }
            if ($observationcanonical === '') {
                continue;
            }

            $command = is_array($commands[$idx] ?? null) ? (array)$commands[$idx] : [];
            $skill = trim((string)($entry['skill'] ?? $command['skill'] ?? ''));
            $input = [];
            if (is_array($entry['executed_input'] ?? null)) {
                $input = (array)$entry['executed_input'];
            } else if (is_array($entry['input'] ?? null)) {
                $input = (array)$entry['input'];
            } else if (is_array($command['input'] ?? null)) {
                $input = (array)$command['input'];
            }

            $issuecodes = array_values(array_unique(array_map('strval', (array)($entry['issue_codes'] ?? []))));
            $status = trim((string)($entry['status'] ?? 'unknown'));
            $queueitemid = trim((string)($queueitemids[$idx] ?? ''));

            $ledgerentry = [
                'thread_id' => $threadid,
                'run_id' => $runid,
                'queue_item_id' => $queueitemid,
                'source' => $source,
                'skill' => $skill,
                'status' => $status,
                'input' => input_normalizer::normalize($input, self::SIGNATURE_OPTS),
                'observation_canonical' => $observationcanonical,
                'observation_full' => $observationfull,
                'produced_outputs' => is_array($entry['produced_outputs'] ?? null) ? (array)$entry['produced_outputs'] : [],
                'issue_codes' => $issuecodes,
                // Engine-generated instructional observations (duck-typed result flag,
                // e.g. wizard.search_skills catalog text) are exempt from anonymization.
                'engine_static' => !empty($entry['observation_engine_static']),
                // The persons the skill declared for its observation (Wunderbyte-GmbH#2614), null when undeclared:
                // the runtime context masks a declared row for exactly these, never with the single-word guess.
                'declared_persons' => \bookingextension_agent\local\wizard\privacy_anonymizer::declared_persons_of($entry),
                'created_at' => $now,
            ];

            $signature = $this->build_signature($ledgerentry);
            if ($signature === '') {
                continue;
            }

            $alreadypresent = false;
            foreach ($entries as $existing) {
                if (!is_array($existing)) {
                    continue;
                }
                if ((string)($existing['signature'] ?? '') === $signature) {
                    $alreadypresent = true;
                    break;
                }
            }
            if ($alreadypresent) {
                continue;
            }

            // What the step declared as created, updated or deleted. It is no part of the signature and is not
            // handed on by get_recent_for_runtime(): it is kept for a later lookup, never sent along.
            $declared = is_array($touched[$idx] ?? null) ? self::normalize_touched_objects($touched[$idx]['groups'] ?? null) : null;
            if ($declared !== null && $status === 'executed') {
                $ledgerentry['touched_objects'] = $declared['groups'];
                $ledgerentry['touched_complete'] = $declared['complete'] && !empty($touched[$idx]['complete']);
            }

            $ledgerentry['signature'] = $signature;
            $entries[] = $ledgerentry;
        }

        if (count($entries) > self::MAX_ENTRIES) {
            $entries = array_slice($entries, -self::MAX_ENTRIES);
        }

        $this->store->set_thread_metadata_value($threadid, self::META_KEY, array_values($entries));
    }

    /**
     * Return compact recent observation entries for SYSTEM_RUNTIME context.
     *
     * @param int $threadid
     * @param int $limit
     * @param bool $withcreated whether each entry also carries its creation time as _created_at
     * @return array[]
     */
    public function get_recent_for_runtime(int $threadid, int $limit = 12, bool $withcreated = false): array {
        $entries = $this->read_entries($threadid);
        if (empty($entries)) {
            return [];
        }

        if ($limit > 0 && count($entries) > $limit) {
            $entries = array_slice($entries, -$limit);
        }

        $runtime = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $observation = trim((string)($entry['observation_canonical'] ?? ''));
            if ($observation === '') {
                continue;
            }

            $row = [
                'skill' => trim((string)($entry['skill'] ?? '')),
                'status' => trim((string)($entry['status'] ?? '')),
                'observation' => $observation,
            ];

            if (!empty($entry['input']) && is_array($entry['input'])) {
                $row['input'] = (array)$entry['input'];
            }
            if (!empty($entry['issue_codes']) && is_array($entry['issue_codes'])) {
                $row['issue_codes'] = array_values(array_map('strval', (array)$entry['issue_codes']));
            }
            if (!empty($entry['engine_static'])) {
                $row['engine_static'] = true;
            }
            if (is_array($entry['declared_persons'] ?? null)) {
                $row['declared_persons'] = array_values(array_map('intval', (array)$entry['declared_persons']));
            }
            if ($withcreated) {
                $row['_created_at'] = (int)($entry['created_at'] ?? 0);
            }

            $runtime[] = $row;
        }

        return $runtime;
    }

    /**
     * The ids of the objects of one kind that the steps of this thread declared with one action.
     *
     * The list says what was declared, not what still exists: a caller checks the objects in the database.
     * It is incomplete when a declaration was cut at MAX_TOUCHED_IDS or when the ledger has reached its cap of
     * entries, so that older ones may have dropped out.
     *
     * @param int $threadid
     * @param string $type The kind of object, as the declaring skill names it ('<component>:<kind>').
     * @param string $action One of TOUCHED_ACTIONS.
     * @return array{ids: int[], complete: bool}
     */
    public function get_touched_ids(int $threadid, string $type, string $action): array {
        $entries = $this->read_entries($threadid);
        $ids = [];
        $complete = count($entries) < self::MAX_ENTRIES;
        foreach ($entries as $entry) {
            if (!is_array($entry['touched_objects'] ?? null)) {
                continue;
            }
            if (empty($entry['touched_complete'])) {
                $complete = false;
            }
            foreach ($entry['touched_objects'] as $group) {
                if (!is_array($group) || ($group['type'] ?? '') !== $type || ($group['action'] ?? '') !== $action) {
                    continue;
                }
                foreach ((array)($group['ids'] ?? []) as $id) {
                    $ids[(int)$id] = (int)$id;
                }
            }
        }

        return ['ids' => array_values($ids), 'complete' => $complete];
    }

    /**
     * The checked declaration of touched objects of one raw skill result, null when the result declares none.
     *
     * Only an executed result counts: the ledger holds what happened, not what was attempted.
     *
     * @param array $result A raw skill result.
     * @return array{groups: array[], complete: bool}|null
     */
    public static function declared_touched_objects(array $result): ?array {
        if ((string)($result['status'] ?? '') !== 'executed' || !array_key_exists(self::RESULT_TOUCHED_OBJECTS, $result)) {
            return null;
        }

        return self::normalize_touched_objects($result[self::RESULT_TOUCHED_OBJECTS]);
    }

    /**
     * Check a declaration of touched objects and bring it into its stored form.
     *
     * A declaration in any other form than a list of groups (type, action, ids) is dropped as a whole, never taken
     * over in part. Groups of the same type and action are merged, ids are unique per group. Above MAX_TOUCHED_IDS
     * ids the rest is cut and the declaration is marked incomplete.
     *
     * @param mixed $raw
     * @return array{groups: array[], complete: bool}|null null when nothing usable was declared
     */
    public static function normalize_touched_objects($raw): ?array {
        if (!is_array($raw) || empty($raw) || array_values($raw) !== $raw) {
            return null;
        }

        $merged = [];
        foreach ($raw as $group) {
            if (!is_array($group)) {
                return null;
            }
            $type = $group['type'] ?? null;
            $action = $group['action'] ?? null;
            $ids = $group['ids'] ?? null;
            if (
                !is_string($type)
                || strlen($type) > 64
                || preg_match('/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/', $type) !== 1
                || !is_string($action)
                || !in_array($action, self::TOUCHED_ACTIONS, true)
                || !is_array($ids)
                || empty($ids)
            ) {
                return null;
            }
            foreach ($ids as $id) {
                $isnumber = is_int($id) || (is_string($id) && ctype_digit($id));
                if (!$isnumber || (int)$id <= 0) {
                    return null;
                }
                $merged[$type . '|' . $action][(int)$id] = (int)$id;
            }
        }

        $groups = [];
        $complete = true;
        $left = self::MAX_TOUCHED_IDS;
        foreach ($merged as $key => $ids) {
            if ($left <= 0) {
                $complete = false;
                break;
            }
            if (count($ids) > $left) {
                $ids = array_slice($ids, 0, $left);
                $complete = false;
            }
            [$type, $action] = explode('|', $key, 2);
            $groups[] = ['type' => $type, 'action' => $action, 'ids' => array_values($ids)];
            $left -= count($ids);
        }

        return ['groups' => $groups, 'complete' => $complete];
    }

    /**
     * Read raw ledger entries from thread metadata.
     *
     * @param int $threadid
     * @return array[]
     */
    private function read_entries(int $threadid): array {
        $value = $this->store->get_thread_metadata_value($threadid, self::META_KEY);
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn($row): bool => is_array($row)));
    }

    /**
     * Build deterministic dedupe signature.
     *
     * @param array $entry
     * @return string
     */
    private function build_signature(array $entry): string {
        $skill = trim((string)($entry['skill'] ?? ''));
        $observation = trim((string)($entry['observation_canonical'] ?? ''));
        if ($skill === '' || $observation === '') {
            return '';
        }

        $parts = [
            (string)($entry['run_id'] ?? 0),
            (string)($entry['queue_item_id'] ?? ''),
            $skill,
            trim((string)($entry['status'] ?? '')),
            $observation,
            json_encode((array)($entry['input'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        ];

        return hash('sha256', implode('|', $parts));
    }
}
