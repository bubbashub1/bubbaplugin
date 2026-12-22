<?php
declare(strict_types=1);

/** Pure extraction rules for values found in public search snippets. */
function bh_lmr_extract_candidate(string $field,string $url,string $snippet): ?string {
    $text=html_entity_decode($snippet,ENT_QUOTES|ENT_HTML5,'UTF-8');
    if($field==='phone'||$field==='contact_phone'){
        if(!preg_match_all('/(?:\\+44\\s?\\(?0?\\)?|0)(?:[\\s().-]*\\d){9,10}/',$text,$m))return null;
        $values=array_values(array_unique(array_map('trim',$m[0])));
        return count($values)===1?$values[0]:null;
    }
    if($field==='contact_email'){
        if(!preg_match_all('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\\.[A-Z]{2,}/i',$text,$m))return null;
        $values=array_values(array_unique(array_filter($m[0],static fn($v)=>filter_var($v,FILTER_VALIDATE_EMAIL))));
        return count($values)===1?$values[0]:null;
    }
    if($field==='facebook_url'||$field==='instagram_url'){
        $domain=$field==='facebook_url'?'facebook.com':'instagram.com';$values=[];
        if(str_contains(strtolower((string)parse_url($url,PHP_URL_HOST)),$domain))$values[]=$url;
        if(preg_match_all('~https?://(?:www\\.)?'.preg_quote($domain,'~').'/[^\\s<>" ]+~i',$text,$m))$values=array_merge($values,$m[0]);
        $values=array_values(array_unique(array_map(static fn($v)=>rtrim($v,'.,;)'),$values)));
        return count($values)===1?$values[0]:null;
    }
    if($field==='booking_url'){
        $scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));$host=(string)parse_url($url,PHP_URL_HOST);
        return in_array($scheme,['http','https'],true)&&$host!==''&&preg_match('/book|booking|timetable|schedule|reserve|classes/i',$url.' '.$text)?$url:null;
    }
    if($field==='website'){
        $scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));$host=(string)parse_url($url,PHP_URL_HOST);
        return in_array($scheme,['http','https'],true)&&$host!==''?$url:null;
    }
    return null;
}
