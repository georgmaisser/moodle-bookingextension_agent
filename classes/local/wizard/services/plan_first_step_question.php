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
 * The question the engine asks when a selection starts a plan.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent\local\wizard\services;

/**
 * Which part of the request does the command built now cover? Asked once, after a selection that starts a plan.
 *
 * The selector names the skill of the first step and lists the further steps as planned_steps; what the first step
 * itself is about it does not say. Told only "the first step of the plan" above the list of the later steps, the
 * construction built one of the later steps in about half of the cases (thread 18396 of 14.12.2026: the trainer for
 * five options, option 1 left out).
 *
 * A key for that step in the selector's own contract was measured on stored prompts on 15.12.2026, in six wordings:
 * each made the model plan a further step for requests it had answered with one command before (44 instead of 30 of
 * 164 first calls; a series with its trainer split 6 of 6 times). So the selector's text stays as it is and the engine
 * asks afterwards, and only when there is a plan: the selector prompt as it was sent, the answer it got, and the
 * question below. A request that needs one command is never asked. The long prefix of the call equals the selection
 * call before it, so a provider's prompt cache can reuse it.
 *
 * Measured on stored plan turns: the step named in 35 of 35 trainer follow-ups; of 38 other plans 34 built the same
 * command as before and 4 a better one.
 */
class plan_first_step_question {
    /** @var string The step of the debug source of this call (st=...); it tells the call from the selection itself. */
    public const SOURCE_STEP = 'first';

    /** @var string The key of the answer. */
    public const KEY = 'current_step_intent';

    /**
     * The question. It is the measured text: a changed word needs a new measurement on the stored prompts.
     *
     * @var string
     */
    public const QUESTION = "[ENGINE QUESTION]\n"
        . 'The JSON object above is your answer. The command of the selected skill is built now; '
        . "the steps in planned_steps are built\n"
        . 'later, each as its own command. Together they cover the request, each part once. '
        . "Which part does the command built now\n"
        . 'cover - the part that none of the planned steps covers? Name it in one short phrase, '
        . "worded exactly like the planned steps.\n"
        . 'Respond now with exactly one JSON object: {"current_step_intent": "<the phrase>"}';

    /** @var int The longest phrase kept; a planned step is a short phrase. */
    private const MAX_LENGTH = 200;

    /**
     * The prompt of the question: the selection call, the answer it got, the question.
     *
     * @param string $selectorprompt The selector prompt as it was sent.
     * @param string $selectoranswer The raw answer of the selector.
     * @return string
     */
    public static function prompt(string $selectorprompt, string $selectoranswer): string {
        return rtrim($selectorprompt) . "\n" . trim($selectoranswer) . "\n\n" . self::QUESTION . "\n\n[ASSISTANT]\n";
    }

    /**
     * The debug source of the question, made from the one of the selection call.
     *
     * @param string $selectionsource
     * @return string
     */
    public static function source(string $selectionsource): string {
        $step = '|st=' . self::SOURCE_STEP . '|';
        $source = str_replace('|st=sr|', $step, $selectionsource, $count);
        return $count > 0 ? $source : rtrim($selectionsource, '|') . $step;
    }

    /**
     * The phrase of an answer, as one line; '' when the answer names none.
     *
     * @param string $raw The raw answer of the model.
     * @return string
     */
    public static function phrase(string $raw): string {
        $raw = trim($raw);
        $value = null;
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && is_string($decoded[self::KEY] ?? null)) {
            $value = $decoded[self::KEY];
        } else if (preg_match('/"' . self::KEY . '"\s*:\s*("(?:[^"\\\\]|\\\\.)*")/u', $raw, $match)) {
            // An answer with words around the object, or with a brace missing.
            $string = json_decode($match[1]);
            $value = is_string($string) ? $string : null;
        }
        if ($value === null) {
            return '';
        }
        $value = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)));
        if ($value === '' || $value === '<the phrase>') {
            return '';
        }
        return \core_text::substr($value, 0, self::MAX_LENGTH);
    }

    /**
     * The planned steps without the one the phrase names.
     *
     * A planned step that says the same as the phrase, word for word, is the step built now listed once more: it is
     * not owed a second time. Upper and lower case and blanks make no difference; a step that only resembles the
     * phrase stays, the engine does not guess. Only the first such step goes: a plan may hold the same step twice.
     *
     * @param array $plannedsteps Steps of the selector, each ['intent' => string] or a string.
     * @param string $phrase
     * @return array
     */
    public static function without_named_step(array $plannedsteps, string $phrase): array {
        $words = static fn(string $text): string => \core_text::strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)));
        if ($words($phrase) === '') {
            return array_values($plannedsteps);
        }
        $kept = [];
        $dropped = false;
        foreach ($plannedsteps as $step) {
            $intent = (string)(is_array($step) ? ($step['intent'] ?? '') : $step);
            if (!$dropped && $words($intent) === $words($phrase)) {
                $dropped = true;
                continue;
            }
            $kept[] = $step;
        }
        return $kept;
    }
}
