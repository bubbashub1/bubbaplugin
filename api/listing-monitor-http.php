<?php
declare(strict_types=1);

/** Shared, hardened HTTP fetcher for Listing Monitor workers. */
require_once __DIR__.'/listing-monitor-website-rules.php';

function bh_lm_public_host(string $host): array {
 $host=strtolower(rtrim($host,'.'));
 if($host===''||strlen($host)>253||preg_match('/[^a-z0-9.:-]/',$host)||$host==='localhost'||str_ends_with($host,'.localhost')||str_ends_with($host,'.local'))throw new RuntimeException('Unsafe or invalid host.');
 if(filter_var($host,FILTER_VALIDATE_IP))$ips=[$host];else{
  $records=@dns_get_record($host,DNS_A|DNS_AAAA);
  if(!is_array($records)||!$records)throw new RuntimeException('DNS lookup failed (NXDOMAIN or no address records).');
  $ips=[];$ipv4=[];
  foreach($records as $record){$ip=(string)($record['ip']??$record['ipv6']??'');if($ip!==''){$ips[]=$ip;if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))$ipv4[]=$ip;}}
  if(!$ips)throw new RuntimeException('DNS lookup failed (no usable address records).');
  if(!$ipv4)throw new RuntimeException('IPv6-only website cannot be checked by this worker yet.');
 }
 foreach($ips as $ip){if(!bh_lm_is_public_ip($ip))throw new RuntimeException('Host resolves to a private or reserved IP address.');}
 return array_values(array_unique(array_filter($ips,static fn($ip)=>filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))));
}
function bh_lm_fetch(string $url): array {
 if(!function_exists('curl_init'))throw new RuntimeException('PHP cURL is unavailable.');
 for($hop=0;$hop<=3;$hop++){
  if(strlen($url)>1000)throw new RuntimeException('Website URL is too long.');
  $p=parse_url($url);
  if(!is_array($p)||!in_array(strtolower((string)($p['scheme']??'')),['http','https'],true)||empty($p['host'])||isset($p['user'])||isset($p['pass']))throw new RuntimeException('Website URL is invalid or uses an unsupported scheme.');
  $scheme=strtolower((string)$p['scheme']);$host=strtolower((string)$p['host']);$port=(int)($p['port']??($scheme==='https'?443:80));
  if(!in_array($port,[80,443],true))throw new RuntimeException('Non-standard website port blocked.');
  $ips=bh_lm_public_host($host);$resolve=[];
  foreach($ips as $ip){if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))$resolve[]=$host.':'.$port.':'.$ip;}
  if(!$resolve)throw new RuntimeException('No safe IPv4 address available for website check.');
  $body='';$bodyTooLarge=false;$redirectLocation='';$ch=curl_init($url);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>15,CURLOPT_MAXREDIRS=>0,CURLOPT_USERAGENT=>'BubbaHub-ListingMonitor/1.0 (+https://bubbahub.co.uk)',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_RESOLVE=>$resolve,CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$redirectLocation):int{if(stripos($line,'Location:')===0)$redirectLocation=trim(substr($line,9));return strlen($line);},CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body,&$bodyTooLarge):int{if(strlen($body)+strlen($chunk)>1048576){$bodyTooLarge=true;return 0;}$body.=$chunk;return strlen($chunk);}]);
  $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$error=curl_error($ch);$location=$redirectLocation;curl_close($ch);
  if($bodyTooLarge)throw new RuntimeException('Website response exceeded the 1 MB safety limit; result is incomplete.');
  if($ok===false&&$status===0)throw new RuntimeException('Website could not be reached: '.($error?:'connection failed'));
  if(in_array($status,[301,302,303,307,308],true)){
   if($hop===3)throw new RuntimeException('Website redirected too many times.');
   if($location==='')throw new RuntimeException('Website redirect did not provide a destination.');
   $url=bh_lm_resolve_redirect($location,$scheme,$host,$port,(string)($p['path']??'/'));continue;
  }
  return ['status'=>$status,'body'=>$body,'url'=>$url];
 }
 throw new RuntimeException('Website redirect could not be checked.');
}
