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

namespace block_ai_difficulties\local;

use context_course;
use stdClass;

/**
 * Builds a lightweight difficulty report from AI Chat logs.
 *
 * @package    block_ai_difficulties
 * @copyright  2026 Rodrigo Valerio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class analyser {

    /** @var int Number of recent days included in the report. */
    private const DEFAULT_DAYS = 30;

    /** @var int Maximum topics shown in the block. */
    private const MAX_TOPICS = 8;

    /** @var int Maximum examples stored per topic. */
    private const MAX_EXAMPLES_PER_TOPIC = 3;

    /** @var int Maximum recent questions shown. */
    private const MAX_RECENT_QUESTIONS = 6;

    /**
     * Get a report for a course context.
     *
     * @param context_course $coursecontext
     * @param int $days
     * @return stdClass
     */
    public static function get_report(context_course $coursecontext, int $days = self::DEFAULT_DAYS): stdClass {
        global $DB;

        $since = time() - ($days * DAYSECS);
        $params = [
            'coursecontextid' => $coursecontext->id,
            'component' => 'block_ai_chat',
            'purpose' => 'chat',
            'deleted' => 0,
            'since' => $since,
        ];

        $sql = "SELECT id, userid, prompttext, timecreated
                  FROM {local_ai_manager_request_log}
                 WHERE coursecontextid = :coursecontextid
                   AND component = :component
                   AND purpose = :purpose
                   AND deleted = :deleted
                   AND timecreated >= :since
              ORDER BY timecreated DESC";

        $records = $DB->get_records_sql($sql, $params);
        $questions = [];
        $studentids = [];

        foreach ($records as $record) {
            if (self::is_staff_user((int) $record->userid, $coursecontext)) {
                continue;
            }

            $question = self::clean_prompt($record->prompttext);
            if ($question === '') {
                continue;
            }

            $questions[] = [
                'userid' => (int) $record->userid,
                'question' => $question,
                'timecreated' => (int) $record->timecreated,
            ];
            $studentids[$record->userid] = true;
        }

        $report = new stdClass();
        $report->days = $days;
        $report->questioncount = count($questions);
        $report->studentcount = count($studentids);
        $report->topics = self::build_topics($questions);
        $report->questiontexts = array_map(fn($question) => $question['question'], $questions);
        $report->signature = self::get_signature($report->questiontexts);
        $report->recentquestions = array_slice(array_map(fn($question) => [
            'question' => s($question['question']),
            'timecreated' => $question['timecreated'],
        ], $questions), 0, self::MAX_RECENT_QUESTIONS);

        return $report;
    }

    /**
     * Build a stable signature for the current question set.
     *
     * @param array $questions
     * @return string
     */
    public static function get_signature(array $questions): string {
        return sha1(json_encode(array_values($questions)));
    }

    /**
     * Exclude teachers/managers/admins from the student difficulty signal.
     *
     * @param int $userid
     * @param context_course $coursecontext
     * @return bool
     */
    private static function is_staff_user(int $userid, context_course $coursecontext): bool {
        if (is_siteadmin($userid)) {
            return true;
        }
        return has_capability('moodle/course:update', $coursecontext, $userid, false)
            || has_capability('moodle/grade:viewall', $coursecontext, $userid, false);
    }

    /**
     * Remove RAG wrapper text and normalise the question.
     *
     * @param string|null $prompt
     * @return string
     */
    private static function clean_prompt(?string $prompt): string {
        if ($prompt === null) {
            return '';
        }
        if (class_exists('\block_ai_chat\local\rag_manager')) {
            $prompt = \block_ai_chat\local\rag_manager::extract_original_prompt($prompt);
        }
        $prompt = trim(html_to_text($prompt));
        $prompt = preg_replace('/\s+/u', ' ', $prompt);
        return trim($prompt);
    }

    /**
     * Build topic groups from repeated keywords.
     *
     * @param array $questions
     * @return array
     */
    private static function build_topics(array $questions): array {
        $topics = [];
        foreach ($questions as $questiondata) {
            $keywords = self::extract_keywords($questiondata['question']);
            foreach ($keywords as $keyword) {
                if (!isset($topics[$keyword])) {
                    $topics[$keyword] = [
                        'label' => $keyword,
                        'count' => 0,
                        'studentids' => [],
                        'examples' => [],
                    ];
                }
                $topics[$keyword]['count']++;
                $topics[$keyword]['studentids'][$questiondata['userid']] = true;
                if (count($topics[$keyword]['examples']) < self::MAX_EXAMPLES_PER_TOPIC) {
                    $topics[$keyword]['examples'][] = s($questiondata['question']);
                }
            }
        }

        foreach ($topics as $keyword => $topic) {
            $topics[$keyword]['studentcount'] = count($topic['studentids']);
            unset($topics[$keyword]['studentids']);
        }

        uasort($topics, function(array $a, array $b): int {
            $countcompare = $b['count'] <=> $a['count'];
            if ($countcompare !== 0) {
                return $countcompare;
            }
            return strcmp($a['label'], $b['label']);
        });

        return array_values(array_slice($topics, 0, self::MAX_TOPICS));
    }

    /**
     * Extract useful Portuguese/English keywords from a question.
     *
     * @param string $question
     * @return array
     */
    private static function extract_keywords(string $question): array {
        $question = \core_text::strtolower($question);
        $question = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $question);
        $words = preg_split('/\s+/', $question, -1, PREG_SPLIT_NO_EMPTY);

        $stopwords = [
            'ainda', 'algo', 'algum', 'alguma', 'alguns', 'algumas', 'aos', 'aqui', 'assim', 'bem', 'cada',
            'como', 'com', 'das', 'de', 'depois', 'dos', 'ela', 'ele', 'eles', 'elas', 'em', 'entre', 'era',
            'essa', 'esse', 'esta', 'este', 'isto', 'mais', 'mas', 'mesmo', 'muito', 'nao', 'não', 'nas',
            'nos', 'num', 'numa', 'onde', 'para', 'pela', 'pelo', 'por', 'porque', 'qual', 'quais', 'quando',
            'que', 'quem', 'sao', 'são', 'sem', 'ser', 'sobre', 'sua', 'suas', 'seu', 'seus', 'tem', 'ter',
            'tudo', 'uma', 'uns', 'the', 'and', 'for', 'are', 'but', 'not', 'you', 'can', 'how', 'what',
            'why', 'who', 'where', 'when',
        ];

        $keywords = [];
        foreach ($words as $word) {
            if (mb_strlen($word, 'UTF-8') < 4 || in_array($word, $stopwords, true)) {
                continue;
            }
            $keywords[$word] = true;
        }

        return array_keys($keywords);
    }
}
