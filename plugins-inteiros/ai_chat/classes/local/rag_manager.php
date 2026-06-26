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

namespace block_ai_chat\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Class rag_manager
 *
 * Handles Retrieval-Augmented Generation (RAG) tasks including
 * resource indexing, text extraction, chunking, and keyword searching.
 *
 * @package    block_ai_chat
 * @copyright  2026 Rodrigo Valerio / Antigravity
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rag_manager {

    const INDEX_VERSION = 'light-2026052701';

    /**
     * Timeout in seconds for the pdftotext subprocess.
     */
    const PDF_TIMEOUT_SECONDS = 6;

    const CHUNK_SIZE = 800;

    const CHUNK_OVERLAP = 80;

    const MAX_CHUNKS_PER_DOCUMENT = 250;

    const MAX_CONTEXT_CHUNKS = 2;

    const PROMPT_QUESTION_MARKER = "\nPergunta: ";

    /**
     * Calculates a lightweight signature representing all course resources.
     * Used for fast change detection.
     *
     * @param int $courseid
     * @return string MD5 signature
     */
    public static function get_course_content_signature(int $courseid): string {
        global $DB;
        $modinfo = get_fast_modinfo($courseid);
        $cms = $modinfo->get_cms();
        $supportedmods = ['resource', 'page', 'folder', 'book'];

        $signatures = [];

        foreach ($cms as $cm) {
            if (!in_array($cm->modname, $supportedmods)) {
                continue;
            }

            switch ($cm->modname) {
                case 'resource':
                    $ctx = \context_module::instance($cm->id);
                    $files = $DB->get_records_select('files', 'contextid = :contextid AND component = :component AND filearea = :filearea AND filename != :dot', [
                        'contextid' => $ctx->id,
                        'component' => 'mod_resource',
                        'filearea' => 'content',
                        'dot' => '.'
                    ], '', 'contenthash');
                    foreach ($files as $file) {
                        $signatures[] = $file->contenthash;
                    }
                    break;

                case 'page':
                    $page = $DB->get_record('page', ['id' => $cm->instance], 'id, content');
                    if ($page) {
                        $signatures[] = sha1($page->content);
                    }
                    break;

                case 'folder':
                    $ctx = \context_module::instance($cm->id);
                    $files = $DB->get_records_select('files', 'contextid = :contextid AND component = :component AND filearea = :filearea AND filename != :dot', [
                        'contextid' => $ctx->id,
                        'component' => 'mod_folder',
                        'filearea' => 'content',
                        'dot' => '.'
                    ], '', 'contenthash');
                    foreach ($files as $file) {
                        $signatures[] = $file->contenthash;
                    }
                    break;

                case 'book':
                    $chapters = $DB->get_records('book_chapters', ['bookid' => $cm->instance, 'hidden' => 0], '', 'id, content');
                    if (!empty($chapters)) {
                        foreach ($chapters as $chapter) {
                            $signatures[] = sha1($chapter->content);
                        }
                    }
                    break;
            }
        }

        sort($signatures);
        return md5(self::INDEX_VERSION . '|' . implode('', $signatures));
    }

    /**
     * Augments the user prompt with course resource context if available.
     *
     * @param string $prompt    The user's question
     * @param int    $contextid The context ID of the block instance
     * @return string The augmented prompt
     */
    public static function augment_prompt(string $prompt, int $contextid): string {
        global $DB;

        try {
            $context = \context::instance_by_id($contextid);
            $coursecontext = \local_ai_manager\ai_manager_utils::find_closest_parent_course_context($context);
            if (!$coursecontext) {
                return $prompt;
            }
            $courseid = $coursecontext->instanceid;
        } catch (\Exception $e) {
            return $prompt;
        }

        try {
            $sigkey = 'course_rag_sig_' . $courseid;
            $currentsignature = self::get_course_content_signature($courseid);
            $savedsignature = get_config('block_ai_chat', $sigkey);

            if ($currentsignature !== $savedsignature) {
                self::index_course_resources($courseid);
                set_config($sigkey, $currentsignature, 'block_ai_chat');
            }
        } catch (\Exception $e) {
            debugging('RAG fast indexing check failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        try {
            $modinfo = get_fast_modinfo($courseid);
        } catch (\Exception $e) {
            return $prompt;
        }

        $visiblecmids = [];
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->uservisible) {
                $visiblecmids[] = $cm->id;
            }
        }

        if (empty($visiblecmids)) {
            return $prompt;
        }

        try {
            $chunks = self::search_relevant_chunks($courseid, $visiblecmids, $prompt);
        } catch (\Exception $e) {
            debugging('RAG search failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return $prompt;
        }

        if (empty($chunks)) {
            return $prompt;
        }

        $contextparts = [];
        $sources = [];
        foreach ($chunks as $chunk) {
            $contextparts[] = "[Recurso: {$chunk->source}]\n" . self::shorten_context_content($chunk->content);
            $sources[$chunk->source] = true;
        }
        $contexttext = implode("\n\n---\n\n", $contextparts);
        $sourcelist = implode(', ', array_keys($sources));

        $augmentedprompt =
            "Usa estes excertos da disciplina se forem relevantes:\n\n" .
            $contexttext .
            "\n\n---\n\n" .
            "Responde em português, de forma curta e direta. " .
            "Se usares informação dos excertos, inclui obrigatoriamente no fim: Fonte: {$sourcelist}. " .
            "Se os excertos não ajudarem, responde normalmente sem inventar fontes.\n\n" .
            "Pergunta: " . $prompt;

        return $augmentedprompt;
    }

    /**
     * Extract the user's original question from an augmented prompt.
     *
     * @param string $prompt
     * @return string
     */
    public static function extract_original_prompt(string $prompt): string {
        $position = mb_strrpos($prompt, self::PROMPT_QUESTION_MARKER, 0, 'UTF-8');
        if ($position === false) {
            return $prompt;
        }
        return trim(mb_substr($prompt, $position + mb_strlen(self::PROMPT_QUESTION_MARKER, 'UTF-8'), null, 'UTF-8'));
    }

    /**
     * Scans and indexes course resources.
     *
     * @param int $courseid     The course to index.
     * @return void
     */
    public static function index_course_resources(int $courseid): void {
        global $DB;

        $modinfo = get_fast_modinfo($courseid);
        $cms = $modinfo->get_cms();
        $supportedmods = ['resource', 'page', 'folder', 'book'];

        $cmids = [];
        foreach ($cms as $cm) {
            if (in_array($cm->modname, $supportedmods)) {
                $cmids[] = $cm->id;
            }
        }

        if (empty($cmids)) {
            $DB->delete_records('block_ai_chat_chunks', ['courseid' => $courseid]);
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED, 'cm', false);
        $params = array_merge(['courseid' => $courseid], $params);
        $DB->delete_records_select('block_ai_chat_chunks', 'courseid = :courseid AND cmid ' . $insql, $params);

        foreach ($cms as $cm) {
            if (!in_array($cm->modname, $supportedmods)) {
                continue;
            }

            $sourcename = $cm->name;
            $contenthash = '';
            $extractcallback = null;

            switch ($cm->modname) {
                case 'resource':
                    $ctx = \context_module::instance($cm->id);
                    $fs = get_file_storage();
                    $files = $fs->get_area_files($ctx->id, 'mod_resource', 'content', 0,
                                                 'sortorder DESC, id ASC', false);
                    if (!empty($files)) {
                        foreach ($files as $f) {
                            if (!$f->is_directory() && $f->get_filename() !== '.') {
                                $contenthash = $f->get_contenthash();
                                $sourcename  = $f->get_filename();
                                $extractcallback = function() use ($f) {
                                    return self::extract_text_from_file($f);
                                };
                                break;
                            }
                        }
                    }
                    break;

                case 'page':
                    $page = $DB->get_record('page', ['id' => $cm->instance], 'id, content');
                    if ($page) {
                        $contenthash = sha1($page->content);
                        $extractcallback = function() use ($page) {
                            return html_to_text($page->content);
                        };
                    }
                    break;

                case 'folder':
                    $ctx = \context_module::instance($cm->id);
                    $fs = get_file_storage();
                    $files = $fs->get_area_files($ctx->id, 'mod_folder', 'content', 0,
                                                 'sortorder DESC, id ASC', false);
                    if (!empty($files)) {
                        $actualfiles = [];
                        foreach ($files as $f) {
                            if (!$f->is_directory() && $f->get_filename() !== '.') {
                                $actualfiles[] = $f;
                            }
                        }
                        if (!empty($actualfiles)) {
                            $hashes = array_map(fn($f) => $f->get_contenthash(), $actualfiles);
                            sort($hashes);
                            $contenthash = sha1(implode('', $hashes));
                            $extractcallback = function() use ($actualfiles) {
                                $text = '';
                                foreach ($actualfiles as $file) {
                                    $text .= "\nArquivo: " . $file->get_filename() . "\n" .
                                             self::extract_text_from_file($file);
                                }
                                return $text;
                            };
                        }
                    }
                    break;

                case 'book':
                    $chapters = $DB->get_records('book_chapters',
                                ['bookid' => $cm->instance, 'hidden' => 0], 'pagenum ASC', 'id, title, content');
                    if (!empty($chapters)) {
                        $hashes = array_map(fn($c) => sha1($c->content), $chapters);
                        $contenthash = sha1(implode('', $hashes));
                        $extractcallback = function() use ($chapters) {
                            $text = '';
                            foreach ($chapters as $ch) {
                                $text .= "\nCapítulo: " . $ch->title . "\n" .
                                         html_to_text($ch->content);
                            }
                            return $text;
                        };
                    }
                    break;
            }

            if (empty($contenthash) || empty($extractcallback)) {
                continue;
            }

            $contenthash = sha1(self::INDEX_VERSION . '|' . $contenthash);

            $existing = $DB->get_record('block_ai_chat_chunks', ['cmid' => $cm->id],
                                        'id, filehash', IGNORE_MULTIPLE);
            if ($existing && $existing->filehash === $contenthash) {
                continue;
            }

            $DB->delete_records('block_ai_chat_chunks', ['cmid' => $cm->id]);

            $extractedtext = '';
            try {
                $extractedtext = $extractcallback();
            } catch (\Exception $e) {
                debugging('RAG text extraction failed for cmid=' . $cm->id . ': ' .
                          $e->getMessage(), DEBUG_DEVELOPER);
            }

            if (empty(trim($extractedtext))) {
                continue;
            }

            $chunks = self::chunk_text($extractedtext);
            foreach ($chunks as $index => $chunkcontent) {
                $record              = new \stdClass();
                $record->courseid    = $courseid;
                $record->cmid        = $cm->id;
                $record->filehash    = $contenthash;
                $record->content     = $chunkcontent;
                $record->chunkindex  = $index;
                $record->source      = $sourcename;
                $record->timecreated = time();
                $DB->insert_record('block_ai_chat_chunks', $record);
            }
        }
    }

    /**
     * Extracts plain text from a stored file based on its mimetype/extension.
     * For PDFs it uses pdftotext with a hard timeout so it never hangs.
     *
     * @param \stored_file $file
     * @return string Extracted text (empty string if unsupported or failed)
     */
    public static function extract_text_from_file(\stored_file $file): string {
        $mimetype = $file->get_mimetype();
        $filename = $file->get_filename();

        if ($mimetype === 'text/plain' ||
                str_ends_with(strtolower($filename), '.txt') ||
                str_ends_with(strtolower($filename), '.md')) {
            return $file->get_content();
        }

        if ($mimetype === 'text/html' ||
                str_ends_with(strtolower($filename), '.html') ||
                str_ends_with(strtolower($filename), '.htm')) {
            return html_to_text($file->get_content());
        }

        if ($mimetype === 'application/pdf' || str_ends_with(strtolower($filename), '.pdf')) {
            return self::extract_pdf($file);
        }

        return '';
    }

    /**
     * Extract text from a PDF using pdftotext with a process timeout.
     * Searches common binary locations inside and outside Docker containers.
     *
     * @param \stored_file $file
     * @return string
     */
    private static function extract_pdf(\stored_file $file): string {
        $candidates = ['/usr/bin/pdftotext', '/usr/local/bin/pdftotext', 'pdftotext'];
        $binary = null;
        foreach ($candidates as $candidate) {
            if ($candidate === 'pdftotext') {
                $found = shell_exec('which pdftotext 2>/dev/null');
                if (!empty(trim((string)$found))) {
                    $binary = trim($found);
                    break;
                }
            } elseif (is_executable($candidate)) {
                $binary = $candidate;
                break;
            }
        }

        if (!$binary) {
            debugging('RAG: pdftotext not found - PDF indexing skipped.', DEBUG_DEVELOPER);
            return '';
        }

        $tempdir  = make_request_directory();
        $temppath = $tempdir . '/' . $file->get_contenthash() . '.pdf';

        if (!$file->copy_content_to($temppath)) {
            return '';
        }

        $cmd = $binary . ' ' . escapeshellarg($temppath) . ' -';
        $descriptorspec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptorspec, $pipes);
        $output  = '';

        if (is_resource($process)) {
            fclose($pipes[0]);

            $deadline = time() + self::PDF_TIMEOUT_SECONDS;
            stream_set_blocking($pipes[1], false);

            while (!feof($pipes[1])) {
                if (time() > $deadline) {
                    proc_terminate($process, 9);
                    break;
                }
                $chunk = fread($pipes[1], 8192);
                if ($chunk !== false) {
                    $output .= $chunk;
                }
                usleep(50000);
            }

            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }

        @unlink($temppath);
        return $output;
    }

    /**
     * Splits a text into overlapping chunks to preserve context across boundaries.
     *
     * @param string $text
     * @param int    $chunksize  Target chunk size in characters
     * @param int    $overlap    Overlap between consecutive chunks
     * @param int    $maxchunks  Max chunks allowed per document
     * @return array
     */
    public static function chunk_text(
            string $text,
            int $chunksize = self::CHUNK_SIZE,
            int $overlap = self::CHUNK_OVERLAP,
            int $maxchunks = self::MAX_CHUNKS_PER_DOCUMENT): array {
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        $length = mb_strlen($text, 'UTF-8');

        if ($length <= $chunksize) {
            return [$text];
        }

        $chunks = [];
        $start = 0;

        while ($start < $length && count($chunks) < $maxchunks) {
            $targetend = min($start + $chunksize, $length);
            $end = $targetend;

            if ($targetend < $length) {
                $window = mb_substr($text, $start, $chunksize, 'UTF-8');

                $lastdot = mb_strrpos($window, '.', 0, 'UTF-8');
                $lastspace = mb_strrpos($window, ' ', 0, 'UTF-8');

                if ($lastdot !== false && $lastdot > (int)($chunksize * 0.5)) {
                    $end = $start + $lastdot + 1;
                } else if ($lastspace !== false && $lastspace > (int)($chunksize * 0.5)) {
                    $end = $start + $lastspace;
                }
            }

            if ($end <= $start) {
                $end = $targetend;
            }

            $chunk = trim(mb_substr($text, $start, $end - $start, 'UTF-8'));
            if ($chunk !== '') {
                $chunks[] = $chunk;
            }

            if ($end >= $length) {
                break;
            }

            $nextstart = $end - $overlap;
            if ($nextstart <= $start) {
                $nextstart = $end;
            }

            $start = $nextstart;
        }

        return $chunks;
    }

    /**
     * Keyword search to find relevant chunks for a query.
     * Only returns chunks from modules the current user can see.
     *
     * @param int    $courseid
     * @param array  $visiblecmids  CM ids the current user has access to
     * @param string $query
     * @param int    $limit         Max chunks to return
     * @return array
     */
    public static function search_relevant_chunks(
            int $courseid, array $visiblecmids, string $query, int $limit = self::MAX_CONTEXT_CHUNKS): array {
        global $DB;

        $keywords = self::extract_keywords($query);
        if (empty($keywords) || empty($visiblecmids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($visiblecmids, SQL_PARAMS_NAMED);
        $params = array_merge(['courseid' => $courseid], $inparams);

        $chunks = $DB->get_records_select(
            'block_ai_chat_chunks',
            "courseid = :courseid AND cmid " . $insql,
            $params,
            '',
            'id, cmid, content, source'
        );

        if (empty($chunks)) {
            return [];
        }

        $scored = [];
        foreach ($chunks as $chunk) {
            $lower = mb_strtolower($chunk->content);
            $score = 0;
            foreach ($keywords as $word) {
                $score += substr_count($lower, $word);
            }
            if ($score > 0) {
                $scored[] = ['chunk' => $chunk, 'score' => $score];
            }
        }

        if (empty($scored)) {
            return [];
        }

        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);

        return array_column(array_slice($scored, 0, $limit), 'chunk');
    }

    /**
     * Keep individual snippets small enough for local models to answer quickly.
     *
     * @param string $content
     * @return string
     */
    private static function shorten_context_content(string $content): string {
        $content = trim(preg_replace('/\s+/u', ' ', $content));
        if (mb_strlen($content, 'UTF-8') <= self::CHUNK_SIZE) {
            return $content;
        }
        return trim(mb_substr($content, 0, self::CHUNK_SIZE, 'UTF-8')) . '...';
    }

    /**
     * Tokenises a query into meaningful keywords, removing short words and stop-words.
     *
     * @param string $query
     * @return array
     */
    public static function extract_keywords(string $query): array {
        $query = mb_strtolower($query);
        $query = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query);
        $words = preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY);

        $stopwords = [
            'que', 'com', 'uma', 'para', 'como', 'mais', 'este', 'esta', 'tudo', 'isso',
            'pelo', 'pela', 'seus', 'suas', 'sem', 'num', 'numa', 'dos', 'das', 'nos',
            'nas', 'aos', 'por', 'sobre', 'entre', 'depois', 'antes', 'uns', 'algum',
            'alguma', 'alguns', 'algumas', 'onde', 'quando', 'quem', 'qual', 'quais',
            'quais', 'são', 'ser', 'foi', 'era', 'tem', 'ter', 'seu', 'sua', 'não',
            'mas', 'também', 'muito', 'bem', 'pode', 'the', 'and', 'que', 'quais',
            'the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'can', 'her',
            'was', 'one', 'our', 'out', 'had', 'has', 'have', 'him', 'his', 'how',
        ];

        $keywords = [];
        foreach ($words as $word) {
            if (mb_strlen($word) >= 3 && !in_array($word, $stopwords)) {
                $keywords[] = $word;
            }
        }

        return array_unique($keywords);
    }
}
