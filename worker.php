<?php
declare(strict_types=1);
require_once __DIR__.'/lib.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
@mkdir(DATA_DIR,0750,true); @mkdir(SERVICE_DIR,0750,true);
$
   if(basename($name)==='.botrocket-folder') { $folder=dirname($dir.'/'.$name); $relFolder=dirname($name); $wantedDirs[$relFolder]=true; if(!is_dir($folder))mkdir($folder,0750,true); @chown($folder,'botrunner'); @chmod($folder,0750); continue; }
   $content=base64_decode((string)$data,true); if($content===false)continue;
   $dest=$dir.'/'.$name; $wanted[$name]=true; $parent=dirname($dest); if(!is_dir($parent))mkdir($parent,0750,true); @chown($parent,'botrunner'); @chmod($parent,0750);
   // Only rewrite changed files; unchanged project files keep their inode and timestamps.
   $existingHash=is_file($dest)?hash_file('sha256',$dest):false; if(!is_string($existingHash) || !hash_equals(hash('sha256',$content),$existingHash)) {
     $tmp=$dest.'.botrocket-tmp'; if(file_put_contents($tmp,$content,LOCK_EX)===false)continue; @chown($tmp,'botrunner'); @chmod($tmp,0440); @rename($tmp,$dest);
   }
   @chown($dest,'botrunner'); @chmod($dest,0440);
 }
 // Remove stale files from the runtime, including files deleted in the web File Manager.
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($it as $item) { $path=$item->getPathname(); if($item->isDir()){ $relDir=str_replace('\\','/',substr($path,strlen($dir)+1)); if(!isset($wantedDirs[$relDir])) @rmdir($path); continue; }
   $rel=str_replace('\\','/',substr($path,strlen($dir)+1));
   if(str_ends_with($rel,'.botrocket-tmp') || !isset($wanted[$rel])) @unlink($path);
 }
 @chown($dir,'botrunner'); @chmod($dir,0750); return $dir;
}
function parse_bot_env(string $file): array {
 $vars=[]; if(!is_file($file)||!is_readable($file)) return $vars;
 $lines=file($file, FILE_IGNORE_NEW_LINES); if($lines===false) return $vars;
 foreach($lines as $line) {
  $line=trim($line); if($line===''||str_starts_with($line,'#')) continue;
  if(str_starts_with($line,'export ')) $line=trim(substr($line,7));
  $pos=strpos($line,'='); if($pos===false) continue;
  $key=trim(substr($line,0,$pos)); $value=trim(substr($line,$pos+1));
  if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/',$key)) continue;
  if(strlen($value)>=2 && (($value[0]==='"'&&str_ends_with($value,'"'))||($value[0]==="'"&&str_ends_with($value,"'")))) $value=substr($value,1,-1);
  elseif(($hash=strpos($value,' #'))!==false) $value=substr($value,0,$hash);
  // Deliberately do not evaluate shell expressions or command substitutions.
  $vars[$key]=$value;
 }
 return $vars;
}
function proc_start_bot(string $id,array $s,array $settings): ?array {
 $dir=sync_files($id,$s);
 $entry=''; $language='';
 $env=parse_bot_env($dir.'/.env');
 $configured=trim((string)($env['BOT_ENTRY']??$env['ENTRY_FILE']??''));
 $candidates=[];
 foreach([$configured,'main.py','bot.py','index.py','app.py','run.py','main.php','bot.php','index.php','app.php'] as $candidate) {
  if($candidate!=='' && !in_array($candidate,$candidates,true)) $candidates[]=$candidate;
 }
 // If the user names the entry file differently (for example PythonHost.py),
 // accept a supported source file instead of leaving the service in Pending forever.
 $itAll=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS));
 foreach($itAll as $f) {
  if(!$f->isFile()) continue;
  $rel=str_replace('\\','/',substr($f->getPathname(),strlen($dir)+1));
  if(str_starts_with($rel,'.venv/') || str_starts_with($rel,'.git/')) continue;
  $ext=strtolower(pathinfo($rel,PATHINFO_EXTENSION));
  if(in_array($ext,['py','php'],true) && !in_array($rel,$candidates,true)) $candidates[]=$rel;
 }
 foreach($candidates as $candidate) {
  if(!fm_worker_entry_valid($candidate)) continue;
  if(is_file($dir.'/'.$candidate)) { $entry=$candidate; break; }
 }
 if($entry==='') {
  $wanted=['main.py','bot.py','index.py','app.py','run.py','main.php','bot.php','index.php','app.php'];
  $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS));
  $matches=[];
  foreach($it as $f) {
   if(!$f->isFile()) continue;
   $rel=str_replace('\\','/',substr($f->getPathname(),strlen($dir)+1));
   if(str_starts_with($rel,'.venv/')) continue;
   if(in_array(basename($rel),$wanted,true)) $matches[]=$rel;
  }
  usort($matches,fn($a,$b)=>((substr_count($a,'/')<=>substr_count($b,'/')) ?: (array_search(basename($a),$wanted,true)<=>array_search(basename($b),$wanted,true)) ?: strcmp($a,$b)));
  if($matches) $entry=$matches[0];
 }
 if($entry==='') { append_log($id,'No runnable Python/PHP source file was found. Upload a .py or .php file; common names are detected automatically, and custom names such as PythonHost.py also work.'); db_patch('services/'.$id,['status'=>'Failed','failures'=>(int)($s['failures']??0)+1]); return null; }
 $language=str_ends_with(strtolower($entry),'.php')?'php':'python';
 $entryDir=dirname($dir.'/'.$entry);
 $req=is_file($dir.'/requirements.txt')?$dir.'/requirements.txt':($entryDir!=$dir && is_file($entryDir.'/requirements.txt')?$entryDir.'/requirements.txt':'');
 $venv='/var/lib/botrocket/venvs/'.$id;
 if($language==='python' && $req!=='') {
  db_patch('services/'.$id,['status'=>'Installing','install_state'=>'installing']);
  append_log($id,'Installing Python requirements into a persistent per-service virtual environment...');
  if(!is_dir($venv.'/bin')) {
   @mkdir(dirname($venv),0750,true); @chown(dirname($venv),'botrunner');
   $out=[]; $cmd='/usr/sbin/runuser -u botrunner -- /usr/bin/python3 -m venv '.escapeshellarg($venv).' 2>&1'; exec($cmd,$out,$code);
   foreach($out as $line) append_log($id,$line);
   if($code!==0) { append_log($id,'Could not create virtual environment (check python3-venv and permissions).'); db_patch('services/'.$id,['status'=>'Failed','install_state'=>'failed']); return null; }
   @chown($venv,'botrunner');
  }
  $pip=$venv.'/bin/pip'; $requirementsHash=hash_file('sha256',$req); $hashFile=$venv.'/.requirements.sha256'; $installedHash=is_file($hashFile)?trim((string)file_get_contents($hashFile)):'';
  if(!hash_equals($requirementsHash,$installedHash)) {
   $out=[]; append_log($id,'Dependencies changed. Checking and installing only the requirements in requirements.txt...');
   $cmd='/usr/sbin/runuser -u botrunner -- /usr/bin/env -i HOME='.escapeshellarg('/home/botrunner').' PATH='.escapeshellarg('/usr/local/bin:/usr/bin:/bin').' PIP_CACHE_DIR=/var/cache/pip-botrocket '.$pip.' install --disable-pip-version-check -r '.escapeshellarg($req).' 2>&1';
   exec($cmd,$out,$code); foreach(array_slice($out,-35) as $line) append_log($id,$line);
   if($code!==0) { append_log($id,'Dependency installation failed. Check requirements.txt and package compatibility.'); db_patch('services/'.$id,['status'=>'Failed','install_state'=>'failed','failures'=>(int)($s['failures']??0)+1]); return null; }
   file_put_contents($hashFile,$requirementsHash,LOCK_EX); @chown($hashFile,'botrunner'); @chmod($hashFile,0440); append_log($id,'Requirements are up to date.');
  } else { append_log($id,'Requirements unchanged; skipped pip install.'); }

 }
 if($language==='python') {
  $python=is_file($venv.'/bin/python')?$venv.'/bin/python':'/usr/bin/python3';
  $main=escapeshellarg($python).' '.escapeshellarg($entry);
 } else $main='/usr/bin/php '.escapeshellarg($entry);
 $envVars=array_merge(['HOME'=>'/home/botrunner','PATH'=>'/usr/local/bin:/usr/bin:/bin','PYTHONUNBUFFERED'=>'1'], $env);
 unset($envVars['BOT_ENTRY'],$envVars['ENTRY_FILE']);
 $envArgs=[];
 foreach($envVars as $key=>$value) if(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/',(string)$key)) $envArgs[]=$key.'='.escapeshellarg((string)$value);
 $inner='cd '.escapeshellarg($dir).' && exec '.$main;
 // Absolute paths and a complete PATH avoid the old `runuser: not found` failure.
 $cmd='/usr/sbin/runuser -u botrunner -- /usr/bin/env -i '.implode(' ',$envArgs).' /bin/sh -c '.escapeshellarg($inner).' 2>&1';
 // Start the wrapper in its own process group so Stop/Restart also terminates child processes.
 $procCmd='/usr/bin/setsid /bin/sh -c '.escapeshellarg($cmd);
 $des=[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
 $proc=@proc_open(['/bin/sh','-c',$procCmd],$des,$pipes,$dir,['PATH'=>'/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin']);
 if(!is_resource($proc)) { append_log($id,'Failed to launch bot process. Verify the Render image includes /usr/sbin/runuser.'); db_patch('services/'.$id,['status'=>'Failed','failures'=>(int)($s['failures']??0)+1]); return null; }
 fclose($pipes[0]); stream_set_blocking($pipes[1],false); stream_set_blocking($pipes[2],false);
 append_log($id,'Bot process launched: '.$entry);
 db_patch('services/'.$id,['status'=>'Starting','install_state'=>'ready','pid'=>0,'failures'=>0,'updated_at'=>time()]);
 $pst=proc_get_status($proc); return ['proc'=>$proc,'pipes'=>$pipes,'started'=>time(),'dir'=>$dir,'last_line'=>microtime(true),'pid'=>(int)($pst['pid']??0)];
}
function hf_backup_configured(): bool {
 if(envv('HF_TOKEN')!=='' && envv('HF_REPO_ID')!=='') return true;
 for($i=1;$i<=50;$i++) if(envv('HF_TOKEN_'.$i)!=='' && envv('HF_REPO_'.$i)!=='') return true;
 return false;
}
function trigger_hf_backup(): void {
 $script=__DIR__.'/hf_backup.py'; if(!is_file($script)) return;
 $python='/usr/bin/python3'; if(!is_executable($python)) return;
 $log='/var/log/botrocket-hf-backup.log';
 $cmd='nohup '.escapeshellarg($python).' '.escapeshellarg($script).' >> '.escapeshellarg($log).' 2>&1 </dev/null &';
 @exec($cmd);
}
function fm_worker_entry_valid(string $name): bool {
 $name=str_replace('\\','/',$name);
 return $name!=='' && !str_starts_with($name,'/') && !str_contains($name,"\0") && !preg_match('~(^|/)\.\.?(/|$)~',$name) && !str_contains($name,'//');
}
wlog('Worker started.');
try {
 $adminEmail=strtolower(trim(envv('ADMIN_EMAIL'))); $adminPass=envv('ADMIN_PASSWORD');
 if($adminEmail!==''&&strlen($adminPass)>=8) {
  $users=(array)db_get('users',[]); $found=false;
  foreach($users as $id=>$u) if(strtolower((string)($u['email']??''))===$adminEmail) { $found=true; if(empty($u['admin'])) db_patch('users/'.$id,['admin'=>true]); break; }
  if(!$found) db_push('users',['email'=>$adminEmail,'password_hash'=>password_hash($adminPass,PASSWORD_DEFAULT),'balance'=>0,'admin'=>true,'banned'=>false,'created_at'=>time(),'plan_id'=>'','plan_expires'=>0]);
 }
} catch(Throwable $e) { wlog('Admin bootstrap error: '.$e->getMessage()); }
while(true) {
 try {
  $settings=settings();
  // Hugging Face is a private encrypted off-site backup; Firebase remains the fast primary database.
  static $lastHfBackup=0; $hfInterval=max(60,(int)envv('HF_BACKUP_INTERVAL','300'));
  if(time()-$lastHfBackup >= $hfInterval && envv('FIREBASE_DB_URL')!=='' && hf_backup_configured()) { $lastHfBackup=time(); trigger_hf_backup(); }
  // Expire paid plans once, preserve Free-origin services, and pause only paid-created services.
  $usersForExpiry=(array)db_get('users',[]);
  foreach($usersForExpiry as $uidExpiry=>$userExpiry) {
   if(!is_array($userExpiry)||empty($userExpiry['plan_id'])||(int)($userExpiry['plan_expires']??0)<=0||(int)$userExpiry['plan_expires']>time()) continue;
   db_patch('users/'.$uidExpiry,['plan_id'=>'','plan_expires'=>0,'last_plan_expired_at'=>time()]);
   foreach((array)db_get('services',[]) as $sidExpiry=>$serviceExpiry) {
    if(!is_array($serviceExpiry)||($serviceExpiry['uid']??'')!==(string)$uidExpiry||empty($serviceExpiry['plan_created'])||!empty($serviceExpiry['plan_expired'])) continue;
    $saved=(string)($serviceExpiry['desired']??'stopped');
    db_patch('services/'.$sidExpiry,['expiry_saved_desired'=>$saved,'desired'=>'stopped','status'=>'Plan Expired','plan_expired'=>true,'restart_token'=>(int)($serviceExpiry['restart_token']??0)+1,'updated_at'=>time()]);
    notify_user((string)$uidExpiry,'Paid service paused','“'.($serviceExpiry['name']??$sidExpiry).'” was paused because your paid plan expired. Renew a plan to reactivate it.','warning',['service_id'=>(string)$sidExpiry]);
   }
   notify_user((string)$uidExpiry,'Paid plan expired','Your paid plan has expired. Free-origin services remain available; services created under the paid plan are paused until you renew.','warning');
  }
  $services=(array)db_get('services',[]);
  foreach($services as $id=>$s) {
   if(!is_array($s))continue; $id=safe_id((string)$id); if(!$id)continue;
   $want=($s['desired']??'stopped')==='running'; $token=(int)($s['restart_token']??0);
   if(isset($running[$id])&&(!$want||(!empty($s['suspended'])||($s['status']??'')==='Suspended'||!empty($s['plan_expired']))||($lastToken[$id]??-1)!==$token)) stop_proc($id);
   if(!empty($s['plan_expired'])) { if(($s['status']??'')!=='Plan Expired')db_patch('services/'.$id,['status'=>'Plan Expired']); continue; }
   if((!empty($s['suspended'])||($s['status']??'')==='Suspended')) { if(($s['status']??'')!=='Suspended')db_patch('services/'.$id,['status'=>'Suspended']); continue; }
   if(!$want) { if(($s['status']??'')!=='Stopped')db_patch('services/'.$id,['status'=>'Stopped']); continue; }
   $u=db_get('users/'.safe_id((string)($s['uid']??'')),[]); if(!$u||!empty($u['banned'])){db_patch('services/'.$id,['status'=>'Stopped','desired'=>'stopped']);continue;}
   if(!empty($settings['maintenance'])){if(($s['queue_reason']??'')!=='Platform maintenance is enabled')notify_user((string)$s['uid'],'Service queued','“'.($s['name']??$id).'” is waiting because platform maintenance is enabled.','warning',['service_id'=>$id]);db_patch('services/'.$id,['status'=>'Pending','queue_reason'=>'Platform maintenance is enabled']);continue;}
   $u['_id']=(string)($s['uid']??''); $owned=all_services($u['_id']);
   if(!user_has_paid_plan($u)&&!service_is_free_origin($s)){db_patch('services/'.$id,['desired'=>'stopped','status'=>'Plan Expired','plan_expired'=>true,'expiry_saved_desired'=>$s['desired']??'stopped','updated_at'=>time()]);notify_user($u['_id'],'Paid service paused','“'.($s['name']??$id).'” needs an active paid plan.','warning',['service_id'=>$id]);continue;}
   if(!service_allowed_by_plan(array_merge($s,['_id'=>$id]),$u,$owned)){if(($s['queue_reason']??'')!=='Your plan service limit has been reached')notify_user($u['_id'],'Service waiting for plan capacity','“'.($s['name']??$id).'” is waiting because your plan service limit has been reached.','warning',['service_id'=>$id]);db_patch('services/'.$id,['status'=>'Pending','queue_reason'=>'Your plan service limit has been reached']);continue;}
   if(isset($running[$id])) {
    $r=&$running[$id]; foreach([1,2] as $n){$pipe=$r['pipes'][$n]; if(is_resource($pipe)){while(($line=fgets($pipe))!==false){append_log($id,rtrim($line));$r['last_line']=microtime(true);}}}
    $st=proc_get_status($r['proc']);
    if(!$st['running']) {
      foreach($r['pipes'] as $p)if(is_resource($p))fclose($p); @proc_close($r['proc']); unset($running[$id]);
      $fresh=db_get('services/'.$id,[]); $fail=(int)($fresh['failures']??0)+1; $newStatus=$fail >= (int)$settings['max_failures']?'Failed':'Pending'; db_patch('services/'.$id,['failures'=>$fail,'status'=>$newStatus,'updated_at'=>time()]); if($newStatus==='Failed'&&($fresh['status']??'')!=='Failed') notify_user((string)$fresh['uid'],'Service failed','“'.($fresh['name']??$id).'” stopped after repeated errors. Check Live Logs for details.','error',['service_id'=>$id]);
      append_log($id,'Bot exited. Failure '.$fail.' of '.(int)$settings['max_failures'].'.');
      $backoff[$id]=time()+min(300,2**min($fail,8));
    } else {
      // Linux proc RSS enforcement. If unavailable, do not pretend it is a hard sandbox.
      $pid=(int)$st['pid']; if($pid>0&&is_readable('/proc/'.$pid.'/status')){$status=file_get_contents('/proc/'.$pid.'/status');if(preg_match('/VmRSS:\s+(\d+)\s+kB/',$status,$m)&&(int)$m[1]>(int)$settings['ram_mb']*1024){append_log($id,'RAM limit exceeded; terminating process.');stop_proc($id);$backoff[$id]=time()+5;}}
      if(($s['status']??'')!=='Running') notify_user((string)$s['uid'],'Service is running','“'.($s['name']??$id).'” is now running.','success',['service_id'=>$id]); db_patch('services/'.$id,['status'=>'Running','queue_reason'=>'','updated_at'=>time()]);
    }
    unset($r); continue;
   }
   if(($s['status']??'')==='Failed'&&(int)($s['failures']??0)>=(int)$settings['max_failures'])continue;
   if(($backoff[$id]??0)>time())continue;
   if(count($running)>=(int)$settings['max_concurrent']){if(($s['queue_reason']??'')!=='Waiting for an available runtime slot')notify_user((string)$s['uid'],'Service queued','“'.($s['name']??$id).'” is waiting for an available runtime slot. It will start automatically.','info',['service_id'=>$id]);db_patch('services/'.$id,['status'=>'Pending','queue_reason'=>'Waiting for an available runtime slot']);continue;}
   $lastToken[$id]=$token; db_patch('services/'.$id,['status'=>'Starting','queue_reason'=>'','updated_at'=>time()]); $r=proc_start_bot($id,$s,$settings); if($r)$running[$id]=$r;
  }
 } catch(Throwable $e){wlog('Worker iteration error: '.$e->getMessage());}
 sleep(2);
}