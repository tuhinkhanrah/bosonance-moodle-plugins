<?php
namespace local_bosonanceqbank;

defined('MOODLE_INTERNAL') || die();

/**
 * Structural inspection only: Moodle's readquestions() can stage embedded files.
 */
class xml_preview {
    public const MAX_BYTES = 10485760;
    public const MAX_RECORDS = 1000;

    public static function parse(string $xml): array {
        if (strlen($xml) > self::MAX_BYTES) {
            throw new \moodle_exception('xmllimit', 'local_bosonanceqbank');
        }
        if (!preg_match('//u', $xml) || preg_match('/<!DOCTYPE/i', $xml)
                || (preg_match('/<\?xml[^?]*encoding\s*=\s*["\']([^"\']+)/i', $xml, $encoding)
                    && strcasecmp($encoding[1], 'UTF-8') !== 0)) {
            throw new \moodle_exception('xmlinvalid', 'local_bosonanceqbank');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            if (!$document->loadXML($xml, LIBXML_NONET) || $document->doctype
                    || !$document->documentElement || $document->documentElement->tagName !== 'quiz'
                    || $document->documentElement->namespaceURI) {
                throw new \moodle_exception('xmlinvalid', 'local_bosonanceqbank');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        $records = $xpath->query('/quiz/*');
        if ($records->length < 1 || $records->length > self::MAX_RECORDS) {
            throw new \moodle_exception('xmllimit', 'local_bosonanceqbank');
        }
        $categories = [];
        $questions = [];
        $currentpath = '';
        foreach ($records as $record) {
            if ($record->tagName !== 'question' || $record->namespaceURI) {
                throw new \moodle_exception('xmlinvalid', 'local_bosonanceqbank');
            }
            $type = $record->getAttribute('type');
            if ($type === 'category') {
                $currentpath = self::text($xpath, $record, 'category/text');
                $segments = explode('/', $currentpath);
                if (count($segments) < 3 || $segments[0] !== '$module$' || $segments[1] !== 'top') {
                    throw new \moodle_exception('xmlpath', 'local_bosonanceqbank');
                }
                foreach (array_slice($segments, 2) as $segment) {
                    if ($segment === '' || $segment === '.' || $segment === '..'
                            || trim($segment) !== $segment || str_contains($segment, '\\')
                            || preg_match('/[\x00-\x1f\x7f]/', $segment)
                            || \core_text::strlen($segment) > 255) {
                        throw new \moodle_exception('xmlpath', 'local_bosonanceqbank');
                    }
                }
                $categories[$currentpath] = $currentpath;
                continue;
            }
            if (!in_array($type, ['multichoice', 'matching', 'numerical', 'bsnegativenum', 'bsconditional',
                    'bsbonusnum', 'bsbonuschoice',
                    'bsexactmulti', 'bsexactmatch'], true)) {
                throw new \moodle_exception('xmltype', 'local_bosonanceqbank');
            }
            if (in_array($type, ['bsnegativenum', 'bsconditional', 'bsbonusnum', 'bsbonuschoice',
                    'bsexactmulti', 'bsexactmatch'], true)
                    && (!\question_bank::is_qtype_installed($type) || !get_config('qtype_' . $type, 'version'))) {
                throw new \moodle_exception('xmltype', 'local_bosonanceqbank');
            }
            $name = self::text($xpath, $record, 'name/text');
            if ($name === '' || \core_text::strlen($name) > 255
                    || self::text($xpath, $record, 'questiontext/text') === '') {
                throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
            }
            $grades = $xpath->query('defaultgrade', $record);
            $defaultmark = null;
            if ($grades->length > 0) {
                $grade = self::text($xpath, $record, 'defaultgrade');
                $defaultmark = self::default_mark($grade);
            }
            if (in_array($type, ['bsexactmulti', 'bsexactmatch'], true) && $defaultmark !== 4.0) {
                throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
            }
            if ($type === 'matching' || $type === 'bsexactmatch') {
                self::validate_matching($xpath, $record);
            } else if (in_array($type, ['multichoice', 'bsconditional', 'bsbonuschoice', 'bsexactmulti'], true)) {
                self::validate_multichoice($xpath, $record);
                if ($type === 'bsbonuschoice' && ($defaultmark === null || $defaultmark <= 0)) {
                    throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                }
                if ($type === 'bsexactmulti'
                        && !in_array(self::text($xpath, $record, 'single'), ['false', '0'], true)) {
                    throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                }
                if ($type === 'bsconditional') {
                    if ($defaultmark === null || $defaultmark <= 0
                            || !in_array(self::text($xpath, $record, 'single'), ['false', '0'], true)) {
                        throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                    }
                    $partial = self::text($xpath, $record, 'partialfraction');
                    $wrong = self::text($xpath, $record, 'wrongfraction');
                    $exactnodes = $xpath->query('exactonly', $record);
                    $exact = $exactnodes->length === 0 ? '0' : self::text($xpath, $record, 'exactonly');
                    if (!in_array($exact, ['0', '1'], true)
                            || ($exact === '1' && (int)get_config('qtype_bsconditional', 'version') < 2026120600)
                            || ($exact === '1' && (float)$partial !== 0.0)) {
                        throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                    }
                    if (!is_numeric($partial) || !is_numeric($wrong)
                            || !is_finite((float)$partial) || !is_finite((float)$wrong)
                            || (float)$partial < 0 || (float)$partial > 1 || (float)$wrong < -1 || (float)$wrong > 0
                            || abs((float)$partial - round((float)$partial, 7)) > 1e-10
                            || abs((float)$wrong - round((float)$wrong, 7)) > 1e-10) {
                        throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                    }
                    $correct = 0;
                    foreach ($xpath->query('answer', $record) as $answer) {
                        $correct += (float)$answer->getAttribute('fraction') > 0 ? 1 : 0;
                    }
                    if (($correct - 1) * (float)$partial > 1) {
                        throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                    }
                    $setnodes = $xpath->query('acceptedsets', $record);
                    if ($setnodes->length > 1) {
                        throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                    }
                    if ($setnodes->length === 1) {
                        $sets = self::text($xpath, $record, 'acceptedsets');
                        if ($sets === '' || $exact !== '1'
                                || (int)get_config('qtype_bsconditional', 'version') < 2026120601) {
                            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                        }
                        \question_bank::get_qtype('bsconditional');
                        $positive = [];
                        $answers = $xpath->query('answer', $record);
                        foreach ($answers as $index => $answer) {
                            if ((float)$answer->getAttribute('fraction') > 0) {
                                $positive[] = $index + 1;
                            }
                        }
                        if (!\qtype_bsconditional::valid_accepted_sets($sets, $positive, $answers->length)) {
                            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                        }
                    }
                }
            } else {
                if (in_array($type, ['bsnegativenum', 'bsbonusnum'], true)
                        && ($defaultmark === null || $defaultmark <= 0)) {
                    throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                }
                self::validate_numerical($xpath, $record, $type === 'bsnegativenum');
            }
            foreach ($xpath->query('.//file', $record) as $file) {
                if ($file->getAttribute('encoding') !== 'base64'
                        || base64_decode(preg_replace('/\s+/', '', $file->textContent), true) === false) {
                    throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                }
            }
            $questions[] = ['name' => $name, 'qtype' => $type === 'matching' ? 'match' : $type,
                'path' => $currentpath, 'defaultmark' => $defaultmark];
        }
        if (!$questions) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        return ['categories' => array_values($categories), 'questions' => $questions];
    }

    private static function text(\DOMXPath $xpath, \DOMElement $node, string $path): string {
        $nodes = $xpath->query($path, $node);
        if ($nodes->length !== 1) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        return trim($nodes->item(0)->textContent);
    }

    private static function default_mark(string $grade): float {
        if (!preg_match('/^[+-]?(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/D',
                $grade, $parts, PREG_UNMATCHED_AS_NULL)) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        $fraction = $parts[1] !== null ? ($parts[2] ?? '') : $parts[3];
        $digits = ltrim(($parts[1] ?? '') . $fraction, '0');
        if ($digits === '') {
            return 0.0;
        }
        if ($grade[0] === '-') {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        $exponent = $parts[4] ?? '0';
        if (strlen(ltrim($exponent, '+-0')) > 4) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        $significant = rtrim($digits, '0');
        $scale = strlen($fraction) - (int)$exponent - (strlen($digits) - strlen($significant));
        if ($scale > 7 || strlen($significant) - $scale > 5) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        return (float)$grade;
    }

    private static function validate_multichoice(\DOMXPath $xpath, \DOMElement $record): void {
        $single = self::text($xpath, $record, 'single');
        if (!in_array($single, ['true', 'false', '1', '0'], true)) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        $answers = $xpath->query('answer', $record);
        $positive = 0.0;
        $correct = 0;
        if ($answers->length < 2) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        foreach ($answers as $answer) {
            $fraction = $answer->getAttribute('fraction');
            if (!is_numeric($fraction) || !is_finite((float)$fraction)
                    || (float)$fraction < -100 || (float)$fraction > 100
                    || self::text($xpath, $answer, 'text') === '') {
                throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
            }
            $positive += max(0, (float)$fraction);
            $correct += (float)$fraction === 100.0 ? 1 : 0;
        }
        if ((in_array($single, ['true', '1'], true) && $correct < 1)
                || (!in_array($single, ['true', '1'], true) && abs($positive - 100) > 0.0001)) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
    }

    private static function validate_matching(\DOMXPath $xpath, \DOMElement $record): void {
        $subquestions = $xpath->query('subquestion', $record);
        $prompts = 0;
        if ($subquestions->length < 3) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        foreach ($subquestions as $subquestion) {
            $prompts += self::text($xpath, $subquestion, 'text') !== '' ? 1 : 0;
            if (self::text($xpath, $subquestion, 'answer/text') === '') {
                throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
            }
        }
        if ($prompts < 2) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
    }

    private static function validate_numerical(\DOMXPath $xpath, \DOMElement $record, bool $negative = false): void {
        $answers = $xpath->query('answer', $record);
        $hascredit = false;
        if ($answers->length < 1) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
        $wildcard = false;
        if ($negative) {
            foreach (['showunits' => '3', 'unitgradingtype' => '0'] as $name => $expected) {
                $nodes = $xpath->query($name, $record);
                if ($nodes->length > 1 || ($nodes->length === 1 && self::text($xpath, $record, $name) !== $expected)) {
                    throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                }
            }
            if ($xpath->query('units/unit', $record)->length) {
                throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
            }
        }
        foreach ($answers as $index => $answer) {
            $fraction = $answer->getAttribute('fraction');
            $value = self::text($xpath, $answer, 'text');
            $tolerance = self::text($xpath, $answer, 'tolerance');
            if (!is_numeric($fraction) || !is_finite((float)$fraction)
                    || (float)$fraction < -100 || (float)$fraction > 100
                    || !is_numeric($tolerance) || !is_finite((float)$tolerance) || (float)$tolerance < 0) {
                throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
            }
            if ($negative && $value === '*') {
                if ($wildcard || $index !== $answers->length - 1 || (float)$fraction >= 0
                        || (float)$tolerance !== 0.0) {
                    throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
                }
                $wildcard = true;
            } else if (!is_numeric($value) || !is_finite((float)$value)
                    || ($negative && (float)$fraction !== 100.0)) {
                throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
            }
            if ($negative && $xpath->query('fraction', $answer)->length) {
                throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
            }
            $hascredit = $hascredit || (float)$fraction > 0;
        }
        if (!$hascredit || ($negative && !$wildcard)) {
            throw new \moodle_exception('xmlquestion', 'local_bosonanceqbank');
        }
    }

}
