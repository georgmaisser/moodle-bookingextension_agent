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
 * Keeps the command a question with a choice was about and writes the user's answer into it.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent\local\wizard\services;

use bookingextension_agent\local\wizard\conversation_store;

/**
 * The answer to a question that offers a choice belongs to the command the question was about.
 *
 * A skill's preflight may end a command with a question the user has to answer by picking one of a list (for
 * example: no booking activity in the context, these are the ones you can use). Such an issue may carry
 * `user_choice`: the input field the choice belongs to and the options, each with the value for that field and
 * the label the question shows. An option may name further texts the user can answer with (`also`, for example
 * the name of a unit without its path). The engine then keeps the command together with the choice. When the
 * user's next message is exactly one of the offered labels (or the value the question showed), the engine writes
 * that value into the field of the kept command and runs it through the usual validation, preflight and card. No
 * planner call builds the command a second time, so nothing the first message gave can get lost.
 *
 * Since 2026-12-09 this holds for commands that change something as well: the continued command comes back as
 * its card and waits for the confirmation like every changing command. Measured before: local_taskflow.create_rule
 * asked which of three units "vertrieb" means; on the answer the planner built the command again and asked for
 * the date the first message had given (Praxissuite T5-a, run t68, thread 17641; values lost after an answer in
 * 2 of 6 conversations of that row on that day).
 *
 * Measured without a model over the Praxissuite runs m8 to m11 (2026-12-07): in 46 conversations the turn after
 * such a question sent the same kind of command again without a value of the first message (rows D4-b 11 of 12,
 * D3-a 9 of 12; thread 17087: `{query: "Yoga"}`, answer "ai", then `{activityquery: "ai"}`).
 *
 * Every other answer goes the way it went before: the planner reads it. The record is engine state. It is never
 * part of a prompt, it is used once, and it ends with its question.
 *
 * Different from the offered choices of a preflight issue (`candidates`, see
 * {@see \bookingextension_agent\local\wizard\services\decision\agent_decision_service::offered_choices()}): those
 * go to the selector for one re-plan in the same turn, because the user's words may already name one of them. A
 * `user_choice` is for a question only the user can answer; it changes nothing in the turn that asks.
 */
final class clarification_answer_service {
    /** Thread metadata key of the kept command. */
    public const METADATA_KEY = 'clarification_pending_command';

    /** Result key under which a clarification carries the choice and its command to the end of the turn. */
    public const RESULT_KEY = 'user_choice';

    /** More options than this are not kept: a cut list could make a label look unique that is not. */
    private const MAX_OPTIONS = 200;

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
     * The choice a preflight question offers the user, together with the command it was about.
     *
     * Structural only: exactly one command in the step and exactly one clarification issue with a well-formed
     * `user_choice`. Anything else yields null - with two commands or two choices an answer cannot be assigned.
     *
     * @param array $issues Preflight issues of the step.
     * @param array $commands The commands of the step as they entered preflight.
     * @return array{field: string, options: array[], command: array}|null
     */
    public static function choice_from_issues(array $issues, array $commands): ?array {
        $commands = array_values(array_filter($commands, 'is_array'));
        if (count($commands) !== 1) {
            return null;
        }
        $skill = trim((string)($commands[0]['skill'] ?? ''));
        $input = $commands[0]['input'] ?? ($commands[0]['parameters'] ?? []);
        if ($skill === '' || !is_array($input)) {
            return null;
        }

        $found = null;
        foreach ($issues as $issue) {
            if (!is_array($issue) || (string)($issue['severity'] ?? '') !== 'needs_clarification') {
                continue;
            }
            if (!isset($issue[self::RESULT_KEY])) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $found = self::normalize_choice($issue[self::RESULT_KEY]);
            if ($found === null) {
                return null;
            }
        }
        if ($found === null) {
            return null;
        }

        $found['command'] = [
            'skill' => $skill,
            'version' => (int)($commands[0]['version'] ?? 1),
            'input' => $input,
        ];
        return $found;
    }

    /**
     * End of a turn: keep the command of an open question with a choice, forget it in every other case.
     *
     * @param int $threadid
     * @param array $result The final result of the turn.
     * @param bool $blockingclarification Whether the turn ends as a real question to the user.
     * @return void
     */
    public function remember(int $threadid, array $result, bool $blockingclarification): void {
        $choice = $blockingclarification ? ($result[self::RESULT_KEY] ?? null) : null;
        $normalized = is_array($choice) ? self::normalize_choice($choice) : null;
        $command = is_array($choice) ? ($choice['command'] ?? null) : null;
        if (
            $normalized === null
            || !is_array($command)
            || trim((string)($command['skill'] ?? '')) === ''
            || !is_array($command['input'] ?? null)
        ) {
            $this->forget($threadid);
            return;
        }
        $this->store->set_thread_metadata_value($threadid, self::METADATA_KEY, json_encode([
            'skill' => trim((string)$command['skill']),
            'version' => (int)($command['version'] ?? 1),
            'input' => $command['input'],
            'field' => $normalized['field'],
            'options' => $normalized['options'],
            // Set when the question the user sees is not the one that listed the options (agent_runtime).
            'labels_only' => !empty($choice['labels_only']),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Drop the kept command.
     *
     * @param int $threadid
     * @return void
     */
    public function forget(int $threadid): void {
        if (trim((string)$this->store->get_thread_metadata_value($threadid, self::METADATA_KEY)) !== '') {
            $this->store->set_thread_metadata_value($threadid, self::METADATA_KEY, '');
        }
    }

    /**
     * The kept command with the user's answer written into its field, when the answer is one offered choice.
     *
     * The answer counts when, without regard to case, surrounding blanks, quotes and closing punctuation, it is the
     * label (or one of the further texts, `also`) of exactly one option, or the value of exactly one option (the
     * value not when the question the user saw was worded by the planner after a re-plan round). A match uses the
     * record up. Without a match the record stays as it is; the end of the turn decides about it as
     * about every record.
     *
     * @param int $threadid
     * @param string $answer The user's message.
     * @return array{skill: string, version: int, input: array}|null
     */
    public function command_for_answer(int $threadid, string $answer): ?array {
        $raw = trim((string)$this->store->get_thread_metadata_value($threadid, self::METADATA_KEY));
        if ($raw === '') {
            return null;
        }
        $record = json_decode($raw, true);
        $choice = is_array($record) ? self::normalize_choice($record) : null;
        if ($choice === null || trim((string)($record['skill'] ?? '')) === '' || !is_array($record['input'] ?? null)) {
            $this->forget($threadid);
            return null;
        }

        $needle = self::normalize_text($answer);
        if ($needle === '') {
            return null;
        }
        $bylabel = [];
        $byvalue = [];
        foreach ($choice['options'] as $option) {
            foreach (array_merge([(string)$option['label']], (array)($option['also'] ?? [])) as $text) {
                if (self::normalize_text((string)$text) === $needle) {
                    $bylabel[] = $option;
                    break;
                }
            }
            if (self::normalize_text((string)$option['value']) === $needle) {
                $byvalue[] = $option;
            }
        }
        $matches = !empty($bylabel) ? $bylabel : (!empty($record['labels_only']) ? [] : $byvalue);
        if (count($matches) !== 1) {
            return null;
        }

        $this->forget($threadid);
        $input = $record['input'];
        $input[$choice['field']] = $matches[0]['value'];
        return [
            'skill' => trim((string)$record['skill']),
            'version' => (int)($record['version'] ?? 1),
            'input' => $input,
        ];
    }

    /**
     * A well-formed choice: a field name and at least one option with a scalar value and a label; an option may
     * carry further texts the user can answer with (`also`).
     *
     * @param mixed $choice
     * @return array{field: string, options: array[]}|null
     */
    private static function normalize_choice($choice): ?array {
        if (!is_array($choice)) {
            return null;
        }
        $field = trim((string)($choice['field'] ?? ''));
        $rawoptions = array_values(array_filter((array)($choice['options'] ?? []), 'is_array'));
        if ($field === '' || empty($rawoptions) || count($rawoptions) > self::MAX_OPTIONS) {
            return null;
        }
        $options = [];
        foreach ($rawoptions as $option) {
            $value = $option['value'] ?? null;
            $label = trim((string)($option['label'] ?? ''));
            if (!is_scalar($value) || is_bool($value) || (string)$value === '' || $label === '') {
                return null;
            }
            $entry = ['value' => $value, 'label' => $label];
            $also = [];
            foreach ((array)($option['also'] ?? []) as $text) {
                $text = is_scalar($text) && !is_bool($text) ? trim((string)$text) : '';
                if ($text !== '' && self::normalize_text($text) !== self::normalize_text($label)) {
                    $also[] = $text;
                }
            }
            if (!empty($also)) {
                $entry['also'] = array_values(array_unique($also));
            }
            $options[] = $entry;
        }
        return ['field' => $field, 'options' => $options];
    }

    /**
     * Text for the comparison of an answer with a label: lower case, single blanks, without surrounding quotes
     * and closing punctuation.
     *
     * @param string $text
     * @return string
     */
    private static function normalize_text(string $text): string {
        $text = \core_text::strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)));
        $text = (string)preg_replace('/[.!?]+$/u', '', $text);
        $text = trim($text, " \t\n\r\0\x0B\"'");
        $text = (string)preg_replace('/^[„“”‚‘’«»]+|[„“”‚‘’«»]+$/u', '', $text);
        return trim($text);
    }
}
