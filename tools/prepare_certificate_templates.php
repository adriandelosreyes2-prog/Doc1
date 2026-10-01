<?php
// Command line only. This script is never served over the web.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }


$templates = [
    'SCHAI CERTIFICATE OF COMPLETION.docx' => [
        'learner' => 'learner {{student_name}}',
        'LRN (Learner Reference Number)' => 'LRN (Learner Reference Number) {{lrn}}',
        'under' => 'under {{track}} / {{strand}}',
        '<w:t>academic</w:t>' => '<w:t>academic {{academic_year}}</w:t>',
        'was ranked' => 'was ranked {{batch_rank}}',
        '<w:t>Average</w:t>' => '<w:t>Average {{gwa}}</w:t>',
        'awarded' => 'awarded {{award}}',
        '<w:t>request</w:t>' => '<w:t>request {{certificate_date}}</w:t>',
        'purposes' => '{{purpose}} purposes',
    ],
    'SCHAI GOOD MORAL CERT.docx' => [
        '<w:t>Date</w:t>' => '<w:t>{{certificate_date}}</w:t>',
        '<w:t>certify</w:t>' => '<w:t>certify {{student_name}}</w:t>',
        'with LRN (Learner Reference Number)' => 'with LRN (Learner Reference Number) {{lrn}}',
        '<w:t>Grade </w:t>' => '<w:t>Grade {{grade_level}} </w:t>',
        'academic year ' => 'academic year {{academic_year}} ',
        '<w:t>request</w:t>' => '<w:t>request {{purpose}}</w:t>',
    ],
];

foreach ($templates as $filename => $replacements) {
    $path = __DIR__ . '/../templates/' . $filename;
    if (!class_exists('ZipArchive') || !is_file($path)) {
        throw new RuntimeException('ZipArchive or template missing: ' . $filename);
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('Unable to open ' . $filename);
    $xml = $zip->getFromName('word/document.xml');
    if ($xml === false) throw new RuntimeException('document.xml missing in ' . $filename);
    foreach ($replacements as $search => $replace) {
        if (!str_contains($xml, $replace)) {
            $xml = str_replace($search, $replace, $xml);
        }
    }
    if ($filename === 'SCHAI GOOD MORAL CERT.docx' && !str_contains($xml, '{{grade_level}}')) {
        $xml = preg_replace('/(<w:t[^>]*>)Grade (<?\/w:t>)/', '$1Grade {{grade_level}} $2', $xml, 1);
    }
    $xml = str_replace('{{general_weighted_average}}', '{{gwa}}', $xml);
    $zip->addFromString('word/document.xml', $xml);
    $zip->close();
    echo "Prepared {$filename}\n";
}
