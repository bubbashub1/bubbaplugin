<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/lib/research-ai.php';

$sources = [
    ['title'=>'Little Acorns Baby Sensory','excerpt'=>'Join Little Acorns every Tuesday for baby sensory sessions. Contact hello@littleacorns.example for details.'],
];
$cases = [
    ['exact evidence accepted', ['suggestions'=>[[
        'field'=>'contact_email','value'=>'hello@littleacorns.example','source_index'=>0,
        'evidence_quote'=>'Contact hello@littleacorns.example for details.'
    ]]], ['contact_email'], 1],
    ['invented value rejected', ['suggestions'=>[[
        'field'=>'contact_email','value'=>'info@littleacorns.example','source_index'=>0,
        'evidence_quote'=>'Contact hello@littleacorns.example for details.'
    ]]], ['contact_email'], 0],
    ['invented quote rejected', ['suggestions'=>[[
        'field'=>'age_range','value'=>'0-5 years','source_index'=>0,
        'evidence_quote'=>'Suitable for children aged 0-5 years.'
    ]]], ['age_range'], 0],
    ['unrequested field rejected', ['suggestions'=>[[
        'field'=>'website','value'=>'https://littleacorns.example','source_index'=>0,
        'evidence_quote'=>'Little Acorns'
    ]]], ['website'], 0],
    ['invalid source index rejected', ['suggestions'=>[[
        'field'=>'contact_email','value'=>'hello@littleacorns.example','source_index'=>9,
        'evidence_quote'=>'Contact hello@littleacorns.example for details.'
    ]]], ['contact_email'], 0],
    ['empty result accepted as no suggestions', ['suggestions'=>[]], ['description'], 0],
];
$failed=0;
foreach($cases as [$label,$payload,$allowed,$expectedCount]){
    $actual=bh_research_ai_validate_suggestions($payload,$sources,$allowed);
    if(count($actual)!==$expectedCount){
        fwrite(STDERR,"FAIL {$label}: got ".count($actual).", expected {$expectedCount}\n");
        $failed++;
    }else echo "PASS {$label}\n";
}
exit($failed===0?0:1);
