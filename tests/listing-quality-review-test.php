<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-quality-review.php';
function quality_check(bool $condition,string $label): void {
    if(!$condition)throw new RuntimeException($label);
}
$rows=[
    ['id'=>1,'title'=>'Music & Play','postcode'=>'EX1 1AA','town'=>'Exeter','category'=>'Baby & Toddler'],
    ['id'=>2,'title'=>'music and play','venue_postcode'=>'ex11aa','town'=>'Exeter','category'=>'baby and toddler'],
    ['id'=>3,'title'=>'Music & Play','postcode'=>'EX2 2BB','town'=>'Exeter','category'=>'Baby & Toddler'],
    ['id'=>4,'title'=>'Yoga','town'=>'Torquay','venue_venue_name'=>'Community Centre','category'=>'Fitness'],
    ['id'=>5,'title'=>'Yoga','venue_town'=>'Torquay','venue_venue_name'=>'Community Centre','category'=>'Fitness'],
    ['id'=>6,'title'=>'Yoga','town'=>'Torquay','venue_venue_name'=>'Other Centre'],
    ['id'=>7,'title'=>'Untitled','postcode'=>'EX1 1AA'],
    ['id'=>8,'title'=>'Untitled','postcode'=>'EX1 1AA'],
    ['id'=>9,'title'=>'Art','town'=>'Exeter','organiser_id'=>9,'postcode'=>'EX1 1AA'],
    ['id'=>10,'title'=>'Art','town'=>'Exeter','organiser_id'=>9,'postcode'=>'EX2 2BB'],
    ['id'=>11,'title'=>'Art','town'=>'Exeter','organiser_id'=>9],
    ['id'=>12,'title'=>'Music & Play','town'=>'Exeter','postcode'=>'EX1 1AA','venue_postcode'=>'EX2 2BB'],
    ['id'=>13,'title'=>'Music & Play','town'=>'Exeter'],
    ['id'=>14,'title'=>'Music & Play','town'=>'Exeter','postcode'=>'EX1'],
    ['id'=>15,'title'=>'Art','town'=>'Exeter','organiser_id'=>10],
    ['id'=>16,'title'=>'Crafts','town'=>'Exeter','organiser_id'=>21],
    ['id'=>17,'title'=>'crafts','town'=>'Exeter','organiser_id'=>21],
];
$original=$rows;
$r=bh_quality_review($rows);
quality_check($rows===$original,'Inputs must not be modified');
quality_check($r['matches'][0]['level']==='stronger'&&$r['matches'][0]['other_ids']===[2],'normalised title and full postcode');
quality_check($r['matches'][1]['other_ids']===[1],'symmetric stronger match');
quality_check($r['matches'][3]['level']==='weaker'&&$r['matches'][3]['other_ids']===[5],'venue and town');
quality_check($r['matches'][15]['level']==='weaker'&&$r['matches'][15]['other_ids']===[17],'organiser and town');
foreach([2,5,6,7,8,9,10,11,12,13,14] as $i)quality_check(!isset($r['matches'][$i]),'no unsupported match at row '.$i);
quality_check($r['category_group_count']===1&&count($r['category_variants'])===3,'category variants grouped, identical labels excluded');
quality_check($r['category_groups'][0]['labels'][0]===['label'=>'Baby & Toddler','count'=>2],'original category labels and counts retained');
$many=[];for($i=1;$i<=100;$i++)$many[]=['id'=>$i,'title'=>'Music','postcode'=>'EX1 1AA'];
$m=bh_quality_review($many);
quality_check(count($m['matches'])===100&&$m['matches'][99]['other_count']===99&&count($m['matches'][99]['other_ids'])===10,'bounded group evidence');
quality_check(bh_quality_postcode('EX1')===''&&bh_quality_postcode('EX1 1AA')==='EX11AA','only full postcodes');
echo "Listing quality review tests passed\n";
