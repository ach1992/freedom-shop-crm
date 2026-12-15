<?php
declare(strict_types=1);

/** Settings presents the actual Owner principal and updater evidence. The
 * existing configuration, admission, journal and update owners stay authoritative. */
function growthOwnerSettingsTabs(string $selected): string {
    $html='<nav class="record-tabs" aria-label="Settings sections">';
    foreach (['account'=>'Account & access','appearance'=>'Appearance','updates'=>'Updates'] as $key=>$label)
        $html.='<a'.($selected===$key?' aria-current="page"':'').' href="'.
            growthOwnerEscape(growthOwnerHref(['view'=>'settings','section'=>$key])).'">'.growthOwnerEscape($label).'</a>';
    return $html.'</nav>';
}
function growthOwnerSettingsAccess(array $config,array $principal): string {
    $html='<div class="workspace-split"><section><h2>Owner account</h2><p class="muted">Configured session identity</p>'.
        '<div class="settings-account"><span class="settings-avatar">'.growthOwnerIcon('account').'</span><div><strong>'.
        growthOwnerEscape($principal['name']).'</strong><small class="muted">Authenticated session</small></div></div>'.
        growthOwnerFacts(['username'=>$principal['name'],'access'=>implode(' · ',array_map('growthOwnerLabel',$principal['capabilities']))]).
        growthOwnerNotice('Account and instance permissions are configured by the installation.').
        '</section><section><h2>Authorized instances</h2><p class="muted">Current configured access</p>'.
        '<div class="table-wrap settings-table" role="region" aria-label="Authorized instances" tabindex="0"><table>'.
        '<thead><tr><th scope="col">Instance</th><th scope="col">Native coordination</th><th scope="col">Access</th></tr></thead><tbody>';
    foreach ($principal['instances'] as $key=>$binding) {
        $coordinate=$binding!==[]&&in_array('coordinate',$principal['capabilities'],true);
        $html.='<tr><td>'.growthOwnerEscape($config['instances'][$key]['name']).'<small class="reference">'.
            growthOwnerEscape($key).'</small></td><td>'.($coordinate?'Yes':'No').'</td><td>'.
            growthOwnerStateBadge('authorized').'</td></tr>';
    }
    return $html.'</tbody></table></div>'.growthOwnerDetails('Technical principal details',$principal).'</section></div>';
}
function growthOwnerSettingsAppearance(): string {
    $html='<section><h2>Appearance</h2><p class="muted">Choose the workspace theme for this browser.</p>'.
        '<fieldset class="settings-theme" data-theme-choices hidden><legend>Workspace theme</legend>';
    foreach (['light'=>['Light','sun'],'dark'=>['Dark','moon'],'system'=>['System','monitor']] as $value=>[$label,$icon])
        $html.='<label class="settings-theme-choice"><input type="radio" name="appearance" data-theme-choice value="'.$value.'">'.
            growthOwnerIcon($icon).'<strong>'.$label.'</strong></label>';
    return $html.'</fieldset><noscript><p>Appearance controls require JavaScript. The system theme is used by default.</p></noscript>'.
        '<p class="muted">System follows your device. The header icon switches between light and dark directly.</p></section>';
}

/** Release notes are remote, untrusted text. Render a small, readable block
 * vocabulary and explicit HTTPS links; unsupported markup stays literal.
 * Preserve the entire original notes separately, including whitespace. */
function growthOwnerReleaseNoteInline(string $line): string {
    $html='';$offset=0;
    preg_match_all('~\[([^\]\r\n]+)\]\((https://[^\s<>()]+)\)~i',$line,$matches,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
    foreach ($matches as $match) {
        [$full,$start]=$match[0];$url=$match[2][0];$parts=parse_url($url);
        $html.=growthOwnerEscape(substr($line,$offset,$start-$offset));
        if (is_array($parts)&&strtolower($parts['scheme']??'')==='https'&&!empty($parts['host'])&&
            !isset($parts['user'])&&!isset($parts['pass'])&&!preg_match('/[\x00-\x20\x7f\\\\]/',$url))
            $html.='<a href="'.growthOwnerEscape($url).'" rel="noreferrer noopener">'.growthOwnerEscape($match[1][0]).'</a>';
        else $html.=growthOwnerEscape($full);
        $offset=$start+strlen($full);
    }
    return $html.growthOwnerEscape(substr($line,$offset));
}
function growthOwnerReleaseNotes(string $notes): string {
    if (trim($notes)==='') return '<p class="muted">No release notes were published.</p>';
    $html='';$list=null;$fence=false;$paragraph=[];
    $flushParagraph=static function()use(&$paragraph,&$html):void {
        if ($paragraph) {$html.='<p>'.growthOwnerReleaseNoteInline(implode("\n",$paragraph)).'</p>';$paragraph=[];}
    };
    $closeList=static function()use(&$list,&$html):void {
        if ($list!==null) {$html.='</'.$list.'>';$list=null;}
    };
    foreach (preg_split('/\r\n|\n|\r/',$notes) as $line) {
        if (preg_match('/^\s*[\x60]{3,}/',$line)) {
            $flushParagraph();$closeList();
            $html.=$fence?'</pre>':'<pre>';
            $fence=!$fence;continue;
        }
        if ($fence) {$html.=growthOwnerEscape($line)."\n";continue;}
        if (trim($line)==='') {$flushParagraph();$closeList();continue;}
        if (preg_match('/^#{1,6}\s+(.+)$/',$line,$m)) {
            $flushParagraph();$closeList();
            $html.='<h4>'.growthOwnerReleaseNoteInline($m[1]).'</h4>';continue;
        }
        if (preg_match('/^\s*(?:([-+*])|(\d+)[.)])\s+(.+)$/',$line,$m)) {
            $flushParagraph();$type=$m[1]!==''?'ul':'ol';
            if ($list!==$type) {
                $closeList();$list=$type;$html.='<'.$type.($type==='ol'?' start="'.growthOwnerEscape($m[2]).'"':'').'>';
            }
            $html.='<li>'.growthOwnerReleaseNoteInline($m[3]).'</li>';continue;
        }
        $closeList();$paragraph[]=$line;
    }
    $flushParagraph();$closeList();
    if ($fence) $html.='</pre>';
    return '<div class="release-notes">'.$html.'</div><details><summary>Original release notes</summary><pre>'.
        growthOwnerEscape($notes).'</pre></details>';
}
function growthOwnerUpdatePhaseLabel(string $phase,array $op): string {
    return match($phase) {
        'queued'=>'Queued','download'=>'Download and verify','staged','preparing'=>'Prepare',
        'prepared'=>'Prepared','migrating'=>'Migrate','migrated'=>'Migrated','activating'=>'Activate',
        'activated'=>'Verify installed runtime','awaiting_web'=>'Verify serving runtime',
        'rolling_back','rollback_activated'=>'Recover previous runtime',
        'rolled_back'=>($op['recovery']??null)==='discarded_unapplied'?'Unapplied update discarded':'Recovered previous runtime',
        'complete'=>'Update verified',default=>growthOwnerLabel($phase)
    };
}
/** The step position comes only from the actual updater phase. Do not
 * estimate percent, infer a worker is running, or show forward completion
 * for a recovery operation. */
function growthOwnerUpdateProgress(array $view): string {
    $position=match($view['phase']) {
        'queued','download'=>0,'staged','preparing'=>1,
        'prepared','migrating','migrated','activating'=>2,
        'activated','awaiting_web'=>3,'complete'=>4,default=>null
    };
    if ($position===null) return '';
    $verifyLabel=$view['phase']==='awaiting_web'||$view['web_verified']!==null?'Verify serving runtime':'Verify installed runtime';
    $steps=['Download and verify','Prepare and drain','Activate managed runtime',$verifyLabel,'Complete'];
    $html='<ol class="settings-progress" aria-label="Update stages">';
    foreach ($steps as $i=>$label) {
        $state=$view['phase']==='complete'||$i<$position?'done':($i===$position?'current':'pending');
        $status=match($state){'done'=>'Completed','current'=>'Current phase',default=>'Not yet confirmed'};
        $html.='<li class="'.$state.'"'.($state==='current'?' aria-current="step"':'').'><span class="step-marker" aria-hidden="true">'.
            ($i+1).'</span><div><strong>'.$label.'</strong><small class="muted">'.$status.'</small></div></li>';
    }
    return $html.'</ol>';
}
function growthOwnerUpdateVersionBox(string $label,string $value,?string $state,bool $target=false): string {
    return '<div class="settings-version'.($target?' target':'').'"><small class="muted">'.growthOwnerEscape($label).
        '</small><strong>'.growthOwnerEscape($value).'</strong>'.($state===null?'':growthOwnerStateBadge($state)).'</div>';
}
function growthOwnerUpdateVerification(array $installed): string {
    $runtime=($installed['files']['verified']??false)?'verified':(isset($installed['files'])?'unverified':'not_available');
    $schema=($installed['verified']??false)?'verified':(($installed['error']['stage']??null)==='installed_schema'?'unverified':'not_available');
    $provenance=$installed['provenance']??null;
    $html='<section><h3>Installation verification</h3><ul class="coverage-list">';
    foreach ([
        ['Runtime identity',$runtime,'Exact managed files'],
        ['Schema status',$schema,'Recorded applied migrations'],
        ['Installed source',$provenance==='official'?'official':($provenance==='manual'?'manual':'not_available'),'Verified identity is required before a managed update']
    ] as [$label,$status,$help])
        $html.='<li><span class="settings-verification-label">'.growthOwnerEscape($label).'</span>'.growthOwnerStateBadge($status).'<small class="muted">'.
            growthOwnerEscape($help).'</small></li>';
    $html.='</ul>';
    if (isset($installed['error'])) $html.=growthOwnerNotice($installed['error']['code'],true);
    $html.=growthOwnerDetails('Installed verification',$installed).
        '<p class="muted">Private configuration and retained records remain outside managed file replacement. Recovery depends on the verified runtime and compatible schema.</p>';
    return $html.'</section>';
}
function growthOwnerUpdateSummary(array $installed,?array $outcome,bool $allowed,array $route,string $csrf): string {
    $checked=$outcome!==null&&array_key_exists('available',$outcome);
    $available=$checked?$outcome['available']:null;
    $installedValue=$installed['version']??(($installed['provenance']??null)==='manual'?'Manual adoption':'Not adopted');
    $html='<div class="workspace-split"><section><h3>Software update</h3><p class="muted">Official Stable channel</p>'.
        '<div class="settings-versions">'.growthOwnerUpdateVersionBox('Installed version',$installedValue,$installed['state']==='unadopted'?null:$installed['state']).
        growthOwnerUpdateVersionBox($available===null?'Release status':'Available Stable',
            $available['version']??($checked?'No newer release':'Not checked'),
            $available!==null?'update_available':null,$available!==null).'</div>';
    if ($installed['state']==='unadopted')
        $html.=growthOwnerNotice('No verified installed identity. Use the documented one-time local adoption before managed updates.').
            '<p><a href="https://github.com/ach1992/freedom-shop-crm/blob/main/docs/INSTALL.md" rel="noreferrer noopener">Installation and update guide</a></p>';
    elseif (!$installed['verified']) $html.=growthOwnerNotice('Installed identity is not verified. Inspect the installation verification before updating.',true);
    if ($checked&&$available===null) $html.=growthOwnerNotice('No newer published Stable release is available.');
    if ($available!==null) {
        $html.='<p class="muted">Published '.growthOwnerEscape($available['published_at']??'Not available').'</p>';
        if (!$allowed) $html.='<p class="muted">This session can inspect releases but cannot start an update.</p>';
    }
    $html.='<div class="actions settings-actions">';
    if ($available!==null&&$allowed&&($installed['verified']??false))
        $html.=growthOwnerPostStart($route,$csrf,'start_update').
            growthOwnerHidden(['release_id'=>$available['release_id'],'selection_sha256'=>$available['selection_sha256']]).
            '<button>Update to '.growthOwnerEscape($available['version']).'</button></form>';
    $html.=growthOwnerPostStart($route,$csrf,'check_updates').
        '<button class="secondary">'.growthOwnerIcon('refresh').' Check for updates</button></form></div>';
    if ($available!==null&&$allowed&&($installed['verified']??false))
        $html.='<p class="muted">The selected release is verified before activation. CRM writers pause only for migration and replacement.</p>';
    if ($available!==null) $html.='<div class="settings-release"><h3>Release notes</h3>'.
        growthOwnerReleaseNotes($available['notes']).'</div>';
    return $html.'</section>'.growthOwnerUpdateVerification($installed).'</div>';
}
function growthOwnerUpdateActivity(string $root,array $config,array $op,array $view,bool $allowed,array $route,string $csrf,?string $verificationFailure=null): string {
    $active=!growthUpdateTerminal($op);$phase=$view['phase'];
    $label=growthOwnerUpdatePhaseLabel($phase,$op);
    $busy=$view['running']||($view['starting']??false);
    $verify=$phase==='awaiting_web'&&$view['error']===null&&$verificationFailure===null;
    $automatic=$active&&($busy||$verify);
    $attention=$view['error']!==null||$verificationFailure!==null||($active&&!$automatic);
    $recovery=in_array($phase,['rolling_back','rollback_activated','rolled_back'],true);
    $html='<div class="workspace-split"><section><h3>'.($active?'Update progress':'Last update').'</h3>'.
        '<p class="muted">Selected release: '.growthOwnerEscape($view['version']).'</p>'.
        '<p role="status"><strong>'.growthOwnerEscape($label).'</strong>'.
        ($view['running']?' — Update activity in progress':(($view['starting']??false)?' — Starting worker; confirmation pending':'')).'</p>'.growthOwnerUpdateProgress($view);
    if ($view['maintenance_pending']??false) $html.=growthOwnerNotice('CRM writers are drained during activation or recovery.');
    if ($view['error']!==null) {
        $code=$view['error']['code'];
        $hint=match($code) {
            'update_backup_tool_unavailable','update_backup_process_unavailable'=>'The CRM backup tool could not start. Check mariadb-dump, PHP process permissions and the private update_executables configuration; then continue the same operation.',
            'update_detach_tool_unavailable','update_worker_process_unavailable','update_worker_launch_failed','update_worker_php_unavailable'=>'The detached worker could not start. Check setsid, matching PHP CLI and process permissions before continuing.',
            'update_backup_dump_failed'=>'The CRM database dump failed. Check schema-scoped credentials, database connectivity and private backup storage.',
            'update_target_process_unavailable','update_target_process_failed'=>'The target PHP process failed. Check the matching PHP CLI and required extensions.',
            'update_target_serving_unverified'=>'The installed runtime is not yet verified by HTTP. Check the actual serving generation and PHP-FPM configuration.',
            default=>'Inspect the exact diagnostic and correct the failed prerequisite before resuming.'
        };
        $html.=growthOwnerNotice($code.' — '.$hint,true);
    }
    if ($verificationFailure!==null) $html.=growthOwnerNotice($verificationFailure.' — Serving verification needs attention. Check runtime and source status, then refresh.',true);
    if ($phase==='awaiting_web') $html.='<p class="muted">Activation completed. Actual authenticated HTTP readback is required before completion.</p>';
    elseif ($active&&!$busy&&$view['error']===null)
        $html.=growthOwnerNotice('No running worker is confirmed. If startup failed, check the PHP CLI, setsid and operation diagnostics, then continue the same operation.');
    if (!$recovery) {
        if ($view['cli_verified']!==null) $html.='<p>CLI runtime verified.</p>';
        if ($view['web_verified']!==null) $html.='<p>HTTP serving runtime verified.</p>';
    } elseif (isset($op['rollback_cli_verified'])) $html.='<p>Previous CLI runtime verified.</p>';
    $html.='</section><section><h3>'.($active?'Operation controls':'Operation receipt').'</h3>'.
        growthOwnerStateBadge($attention?'attention_required':($active?'in_progress':$phase)).
        '<div class="actions settings-actions">';
    if ($active) {
        if ($allowed&&!$busy&&!$verify) {
            if (!in_array($phase,['rolling_back','rollback_activated'],true))
                $html.=growthOwnerPostStart($route,$csrf,'continue_update').
                    growthOwnerHidden(['update_id'=>$view['id']]).'<button>Continue update</button></form>';
            if (growthUpdateCanRollback($root,$config,$op))
                $html.=growthOwnerPostStart($route,$csrf,'rollback_update').
                    growthOwnerHidden(['update_id'=>$view['id']]).'<button class="secondary">'.
                    (growthUpdateUnapplied($root,$config,$op)?'Discard unapplied update':'Recover previous runtime').'</button></form>';
        }
        $primary=$allowed&&!$busy&&!$verify&&!in_array($phase,['rolling_back','rollback_activated'],true);
        $html.='<a class="button-link'.($primary?' secondary-link':'').'"'.($automatic?' data-update-refresh':'').' href="'.growthOwnerEscape(growthOwnerHref($route)).'">Refresh progress</a>';
    }
    $html.='</div>';
    if ($automatic) $html.='<p class="muted">Progress refreshes automatically while this page is active. Closing the browser does not cancel the worker.</p>';
    elseif ($active&&!$allowed) $html.='<p class="muted">This session can inspect progress but cannot resume or recover an update.</p>';
    if ($view['error']!==null) $html.=growthOwnerDetails('Diagnostic',$view['error']);
    return $html.growthOwnerDetails('Operation diagnostics',$view).'</section></div>';
}
function growthOwnerUpdateSection(string $root,array $config,array $principal,string $csrf,
    ?array $outcome=null,bool $maintenance=false,?string $verificationFailure=null): string {
    // The existing direct Settings URL is still the managed update entry.
    // Both ordinary serving and the maintenance control snapshot use this
    // same presentation and the same authenticated action handler.
    $route=['view'=>'settings','section'=>'updates'];
    $html='<h2 class="settings-section-title">Updates</h2>';
    $allowed=in_array('maintain',$principal['capabilities'],true);
    try {
        $op=null;$view=growthUpdateOperationView($root,$op);
        $active=$op!==null&&!growthUpdateTerminal($op);
        if (!$active&&!$maintenance) $html.=growthOwnerUpdateSummary(
            $outcome['installed']??growthUpdateInstalled($root,$config),$outcome,$allowed,$route,$csrf);
        if ($view!==null&&$op!==null) $html.=growthOwnerUpdateActivity($root,$config,$op,$view,$allowed,$route,$csrf,$verificationFailure);
        elseif ($maintenance) $html.=growthOwnerNotice('Serving verification is not yet available.',true);
    } catch(Throwable $e) {$html.=growthOwnerNotice(growthError($e,'update_status')['code'],true);}
    return $html;
}
function growthOwnerSettings(array $config,array $principal,array $route,string $csrf,?array $outcome): string {
    $root=dirname(__DIR__);
    // Actual authenticated serving readback, not merely a file digest.
    $op=growthUpdateOperation($root);
    $verificationFailure=null;
    if (($op['phase']??null)==='awaiting_web') {
        try {
            if (growthRun($config,'status')['ok']) growthUpdateRecordWeb($root,$config,'owner');
            else $verificationFailure='update_serving_status_unavailable';
        } catch(Throwable $e) {$verificationFailure=growthError($e,'serving_verification')['code'];}
    }
    $section=$route['section']??'updates';
    if (!in_array($section,['account','appearance','updates'],true)) $section='updates';
    return '<h1>Settings</h1><p class="muted">Manage the workspace presentation and inspect installation status.</p>'.
        growthOwnerSettingsTabs($section).match($section) {
            'account'=>growthOwnerSettingsAccess($config,$principal),
            'appearance'=>growthOwnerSettingsAppearance(),
            'updates'=>growthOwnerUpdateSection($root,$config,$principal,$csrf,$outcome,false,$verificationFailure)
        };
}
