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
 * Main block class for AI learning difficulties.
 *
 * @package    block_ai_difficulties
 * @copyright  2026 Rodrigo Valerio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use block_ai_difficulties\local\analyser;

/**
 * Block that summarises student difficulties from AI Chat questions.
 */
class block_ai_difficulties extends block_base {

    /** @var int Max questions sent to the AI summariser. */
    private const MAX_AI_QUESTIONS = 30;

    /**
     * Initialise the block title.
     *
     * @return void
     */
    public function init(): void {
        $this->title = get_string('pluginname', 'block_ai_difficulties');
    }

    /**
     * Restrict the block to courses.
     *
     * @return array
     */
    public function applicable_formats(): array {
        return [
            'course-view' => true,
            'site-index' => false,
            'my' => false,
            'mod' => false,
        ];
    }

    /**
     * Only one instance per page is useful.
     *
     * @return bool
     */
    public function instance_allow_multiple(): bool {
        return false;
    }

    /**
     * Build block content.
     *
     * @return stdClass
     */
    public function get_content(): stdClass {
        global $COURSE, $OUTPUT, $PAGE;

        if ($this->content !== null) {
            return $this->content;
        }

        $this->content = new stdClass();
        $this->content->text = '';
        $this->content->footer = '';

        if (empty($COURSE->id) || $COURSE->id == SITEID) {
            return $this->content;
        }

        $coursecontext = context_course::instance($COURSE->id);
        if (!has_capability('block/ai_difficulties:view', $this->context)) {
            return $this->content;
        }

        $PAGE->requires->css('/blocks/ai_difficulties/styles.css');

        $report = analyser::get_report($coursecontext);
        $summary = $this->get_cached_summary($COURSE->id);
        $refresh = optional_param('ai_difficulties_refresh', 0, PARAM_INT);
        if ($refresh === (int) $this->instance->id && confirm_sesskey()
                && !empty($report->questioncount)
                && (!$summary || $summary->signature !== $report->signature || empty($summary->success))) {
            $summary = $this->generate_ai_summary($coursecontext, $COURSE->id, $report);
        }

        $this->content->text = $this->render_report($report, $OUTPUT, $summary);

        return $this->content;
    }

    /**
     * Render the report as compact block HTML.
     *
     * @param stdClass $report
     * @param core_renderer $output
     * @param stdClass|null $summary
     * @return string
     */
    private function render_report(stdClass $report, core_renderer $output, ?stdClass $summary): string {
        if (empty($report->questioncount)) {
            return html_writer::div(
                get_string('allclear', 'block_ai_difficulties'),
                'block_ai_difficulties-empty'
            );
        }

        $summarydata = (object) [
            'questions' => $report->questioncount,
            'students' => $report->studentcount,
        ];

        $html = html_writer::start_div('block_ai_difficulties-report');
        $html .= html_writer::div(get_string('analyticsnote', 'block_ai_difficulties'), 'small text-muted mb-2');
        $html .= html_writer::div(get_string('lastdays', 'block_ai_difficulties', $report->days), 'small text-muted');
        $html .= html_writer::div(get_string('summary', 'block_ai_difficulties', $summarydata), 'font-weight-bold mb-2');
        $html .= $this->render_ai_summary($report, $summary);

        $html .= html_writer::tag('h6', get_string('topics', 'block_ai_difficulties'));
        $html .= html_writer::start_tag('ol', ['class' => 'block_ai_difficulties-topics']);
        foreach ($report->topics as $topic) {
            $meta = $topic['count'] . ' ' . get_string('questions', 'block_ai_difficulties')
                . ' / ' . $topic['studentcount'] . ' ' . get_string('students', 'block_ai_difficulties');
            $item = html_writer::div(s($topic['label']), 'block_ai_difficulties-topicname');
            $item .= html_writer::div($meta, 'small text-muted');
            if (!empty($topic['examples'])) {
                $item .= html_writer::start_tag('details');
                $item .= html_writer::tag('summary', get_string('examples', 'block_ai_difficulties'));
                $item .= html_writer::start_tag('ul');
                foreach ($topic['examples'] as $example) {
                    $item .= html_writer::tag('li', $example);
                }
                $item .= html_writer::end_tag('ul');
                $item .= html_writer::end_tag('details');
            }
            $html .= html_writer::tag('li', $item);
        }
        $html .= html_writer::end_tag('ol');

        if (!empty($report->recentquestions)) {
            $html .= html_writer::tag('h6', get_string('recentquestions', 'block_ai_difficulties'));
            $html .= html_writer::start_tag('ul', ['class' => 'block_ai_difficulties-recent']);
            foreach ($report->recentquestions as $question) {
                $html .= html_writer::tag('li', $question['question']);
            }
            $html .= html_writer::end_tag('ul');
        }

        $html .= html_writer::end_div();
        return $html;
    }

    /**
     * Render the cached AI summary and refresh action.
     *
     * @param stdClass $report
     * @param stdClass|null $summary
     * @return string
     */
    private function render_ai_summary(stdClass $report, ?stdClass $summary): string {
        global $PAGE;

        $html = html_writer::start_div('block_ai_difficulties-ai-summary');
        $html .= html_writer::tag('h6', get_string('aisummary', 'block_ai_difficulties'));

        if ($summary && !empty($summary->summary)) {
            $classes = 'block_ai_difficulties-ai-summary-content';
            if ($summary->signature !== $report->signature) {
                $classes .= ' block_ai_difficulties-outdated';
            }
            $html .= html_writer::div(format_text($summary->summary, FORMAT_MARKDOWN, ['filter' => false]), $classes);
            $html .= html_writer::div(userdate($summary->timecreated), 'small text-muted');
            if ($summary->signature !== $report->signature) {
                $html .= html_writer::div(get_string('summaryoutdated', 'block_ai_difficulties'), 'small text-warning');
            }
        } else {
            $html .= html_writer::div(get_string('nosummary', 'block_ai_difficulties'), 'small text-muted');
        }

        $url = new moodle_url($PAGE->url, [
            'ai_difficulties_refresh' => $this->instance->id,
            'sesskey' => sesskey(),
        ]);
        $html .= html_writer::link($url, get_string('generatesummary', 'block_ai_difficulties'),
            ['class' => 'btn btn-secondary btn-sm mt-2']);
        $html .= html_writer::end_div();

        return $html;
    }

    /**
     * Get cached summary for a course.
     *
     * @param int $courseid
     * @return stdClass|null
     */
    private function get_cached_summary(int $courseid): ?stdClass {
        $raw = get_config('block_ai_difficulties', 'summary_course_' . $courseid);
        if (empty($raw)) {
            return null;
        }
        $decoded = json_decode($raw);
        return is_object($decoded) ? $decoded : null;
    }

    /**
     * Store cached summary.
     *
     * @param int $courseid
     * @param stdClass $summary
     * @return void
     */
    private function set_cached_summary(int $courseid, stdClass $summary): void {
        set_config('summary_course_' . $courseid, json_encode($summary), 'block_ai_difficulties');
    }

    /**
     * Generate an AI summary from student questions.
     *
     * @param context_course $coursecontext
     * @param int $courseid
     * @param stdClass $report
     * @return stdClass
     */
    private function generate_ai_summary(context_course $coursecontext, int $courseid, stdClass $report): stdClass {
        $summary = new stdClass();
        $summary->signature = $report->signature;
        $summary->timecreated = time();
        $summary->success = false;

        $questions = array_slice($report->questiontexts, 0, self::MAX_AI_QUESTIONS);
        $questionlines = array_map(fn($question) => '- ' . trim($question), $questions);
        $prompt = "És um assistente pedagógico para professores.\n"
            . "Analisa estas perguntas feitas por alunos ao AI Chat e identifica a parte da matéria com maior dificuldade.\n"
            . "Responde em português europeu, de forma curta, com:\n"
            . "1. Matéria com maior dificuldade\n"
            . "2. Porque parece ser uma dificuldade\n"
            . "3. Sugestão prática para o professor\n"
            . "Não inventes nomes de alunos e não incluas dados pessoais.\n\n"
            . "Perguntas dos alunos:\n" . implode("\n", $questionlines);

        try {
            $manager = new \local_ai_manager\manager('chat');
            $result = $manager->perform_request($prompt, 'block_ai_difficulties', $coursecontext->id);
            if ($result->get_code() === 200) {
                $summary->summary = $result->get_content();
                $summary->success = true;
            } else {
                $summary->summary = get_string('summaryerror', 'block_ai_difficulties', $result->get_errormessage());
            }
        } catch (Throwable $exception) {
            $summary->summary = get_string('summaryerror', 'block_ai_difficulties', $exception->getMessage());
        }

        $this->set_cached_summary($courseid, $summary);
        return $summary;
    }
}
