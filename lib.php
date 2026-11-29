<?php
declare(strict_types=1);
require_once __DIR__.'/config.php';
ini_set('display_errors','0');
ini_set('log_errors','1');
set_exception_handler(function(Throwable $e): void {
    error_log('BOTROCKET uncaught exception: '.$e->getMessage());
    if(!headers_sent()) {
        http_response_code(503);
        ns/'.safe_id($uid),[]);
    uasort($items,fn($a,$b)=>(int)($b['created_at']??0)<=>(int)($a['created_at']??0));
    return $items;
}
function service_allowed_by_plan(array $service,array $user,array $owned): bool {
    $limit=(int)(plan_for($user)['max_services']??settings()['free_services']);
    if(user_has_paid_plan($user)) {
        $count=count($owned); $index=0;
        foreach($owned as $one){if(($one['_id']??'')===($service['_id']??''))break;$index++;}
        return $index<$limit;
    }
    if(!service_is_free_origin($service)) return false;
    $free=[]; foreach($owned as $one) if(service_is_free_origin($one)) $free[]=$one;
    $index=0; foreach($free as $one){if(($one['_id']??'')===($service['_id']??''))break;$index++;}
    return $index<$limit;
}
function flash(string $msg,string $type='ok'): void { $_SESSION['flash']=['msg'=>$msg,'type'=>$type]; }
function otp_api_send(string $email,string $otp): void {
    $url=envv('OTP_API_URL','https://otpapi-seven.vercel.app/api/send-email');
    $payload=json_encode(['receiver_email'=>$email,'otp'=>$otp],JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $raw=curl_exec($ch); $err=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($raw===false || $code<200 || $code>=300) throw new RuntimeException('We could not send the verification email right now. Please try again.');
}
function otp_begin(string $purpose,string $email,array $data=[]): void {
    $now=time(); $otp=(string)random_int(100000,999999);
    $_SESSION['otp']=['purpose'=>$purpose,'email'=>$email,'data'=>$data,'hash'=>password_hash($otp,PASSWORD_DEFAULT),'expires_at'=>$now+600,'attempts'=>0,'last_sent'=>$now,'verified'=>false];
    otp_api_send($email,$otp);
}
function otp_resend(): void {
    $o=$_SESSION['otp']??null; if(!is_array($o)||empty($o['purpose'])||empty($o['email'])) throw new RuntimeException('OTP session expired. Start again.');
    if((int)($o['expires_at']??0)<time()) { unset($_SESSION['otp']); throw new RuntimeException('OTP session expired. Start again.'); }
    if(time()-(int)($o['last_sent']??0)<30) throw new RuntimeException('Please wait 30 seconds before requesting another OTP.');
    $otp=(string)random_int(100000,999999); $o['hash']=password_hash($otp,PASSWORD_DEFAULT); $o['last_sent']=time(); $o['attempts']=0; $_SESSION['otp']=$o; otp_api_send((string)$o['email'],$otp); flash('A new OTP has been sent.','ok');
}
function otp_verify(string $otp): void {
    $o=$_SESSION['otp']??null; if(!is_array($o)||empty($o['purpose'])||empty($o['hash'])) throw new RuntimeException('OTP session expired. Start again.');
    if((int)($o['expires_at']??0)<time()) { unset($_SESSION['otp']); throw new RuntimeException('OTP session expired. Start again.'); }
    if(!preg_match('/^\d{6}$/',$otp)) throw new RuntimeException('Enter the 6-digit OTP.');
    $attempts=(int)($o['attempts']??0)+1; $o['attempts']=$attempts; $_SESSION['otp']=$o;
    if($attempts>5) { unset($_SESSION['otp']); throw new RuntimeException('Too many incorrect OTP attempts. Start again.'); }
    if(!password_verify($otp,(string)$o['hash'])) throw new RuntimeException('Incorrect OTP. Please try again.');
}

function render_header(string $title): void {
    $s=settings(); $user=current_user();
    $unread=0; if($user){foreach(user_notifications((string)$user['_id']) as $n)if(empty($n['read']))$unread++;}
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#080b14"><meta name="description" content="BOTROCKET — manage, deploy and monitor your bots in one premium workspace."><link rel="manifest" href="/manifest.webmanifest"><link rel="icon" type="image/svg+xml" href="/assets/favicon.svg"><link rel="apple-touch-icon" href="/assets/icon-192.png"><title>'.h($title).' · '.h($s['site_name']).'</title><link rel="stylesheet" href="/assets/style.css"></head><body><div class="ambient"></div><header class="top"><a class="brand" href="/"><span class="brandmark"><img src="/assets/icon-192.png" alt=""></span>'.h($s['site_name']).'</a><nav><a href="/#features">Features</a><a href="/#plans">Plans</a>'.($user?'<a href="/?page=notifications" class="notification-nav">♧ Notifications'.($unread?'<b>'.(int)$unread.'</b>':'').'</a><a class="navbtn" href="/?page=dashboard">Dashboard</a>':'<a class="navbtn" href="/?page=auth">Login / Sign up</a>').'</nav></header><main class="wrap">';
    if(!empty($_SESSION['flash'])) { $f=$_SESSION['flash']; unset($_SESSION['flash']); echo '<div class="flash '.h($f['type']).'">'.h($f['msg']).'</div>'; }
}
function render_footer(): void { echo '</main><footer class="footer">© '.date('Y').' BOTROCKET · Built for your bots, designed for reliability.</footer><div id="page-progress" aria-hidden="true"></div><div id="page-loading" aria-live="polite" aria-label="Loading" hidden><span class="loading-orb"></span><span>Working…</span></div><script>
(()=>{const bar=document.getElementById("page-progress"),overlay=document.getElementById("page-loading");let done=false;const show=()=>{done=false;bar.classList.add("active");};document.addEventListener("click",e=>{const a=e.target.closest("a[href]");if(a&&!e.defaultPrevented&&!e.ctrlKey&&!e.metaKey&&!e.shiftKey&&a.target!=="_blank"){const href=a.getAttribute("href")||"";if(href.startsWith("/")&&!href.startsWith("/#")&&!href.startsWith("/?page=service")||href.startsWith("/?page=service")){show();}}});document.addEventListener("submit",e=>{const f=e.target;if(!(f instanceof HTMLFormElement)||f.dataset.noLoading==="1")return;if(f.checkValidity()){show();const b=f.querySelector("button[type=submit],button:not([type])");if(b&&!b.disabled){b.dataset.oldLabel=b.innerHTML;b.innerHTML="<span class=\"btn-spinner\"></span> Please wait";b.disabled=true;}if(overlay)overlay.hidden=false;}});window.addEventListener("pageshow",()=>{done=true;bar.classList.remove("active");if(overlay)overlay.hidden=true;});const revealTargets=document.querySelectorAll(".contentsection,.hero-copy,.hero-visual,.metrics>div,.feature,.step,.plan,.servicecard,.stat,.plan-summary,.notification-card,.admin-service-card");revealTargets.forEach((el,i)=>{el.setAttribute("data-reveal","");el.style.setProperty("--reveal-delay",Math.min(i%6,5)*70+"ms")});if("IntersectionObserver" in window){document.documentElement.classList.add("has-reveal");const io=new IntersectionObserver(entries=>entries.forEach(entry=>{if(entry.isIntersecting){entry.target.classList.add("is-visible");io.unobserve(entry.target)}}),{threshold:.08,rootMargin:"0px 0px -35px 0px"});revealTargets.forEach(el=>io.observe(el))}else revealTargets.forEach(el=>el.classList.add("is-visible"));if("serviceWorker" in navigator){window.addEventListener("load",()=>navigator.serviceWorker.register("/sw.js").catch(()=>{}));}})();
</script></body></html>'; }
function field(string $name,string $label,string $type='text',string $value=''): void { echo '<label>'.h($label).'<input name="'.h($name).'" type="'.h($type).'" value="'.h($value).'" required></label>'; }
function post_only(): void { if($_SERVER['REQUEST_METHOD']!=='POST') redirect('/'); csrf_check(); }