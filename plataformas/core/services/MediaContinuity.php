<?php
declare(strict_types=1);

/** Solo Desarrollo. Toda recuperación exige una nueva autorización del titular activo. */
final class MediaContinuity
{
    private const RECOVERY_SECONDS = 1800;
    private const MAX_SECONDS = 86400;

    private static function now(): int { return time(); }

    public static function enabled(): bool
    {
        return ProgressiveMedia::enabled() && getenv('AV_CONTINUITY') === '1';
    }

    /** A single attempt key, with a separate queue identifier for each evidence segment. */
    public static function initialize(bool $test, int $parent, int $id): array
    {
        $user = current_user();
        if (!self::enabled() || !$user || session_status() !== PHP_SESSION_ACTIVE) {
            throw new RuntimeException('Sesión audiovisual no disponible.');
        }
        $grant = [
            'test' => $test, 'parent' => $parent, 'id' => $id,
            'user' => (int) $user['id'], 'company' => (int) $user['company_id'],
            'rights' => self::rights(),
        ];
        $row = self::read($grant);
        if (!$row || !in_array($row['status'], ['recording', 'uploading'], true)) {
            throw new RuntimeException('Evidencia no disponible.');
        }
        $target = self::target($grant, $row);
        foreach ($_SESSION['av_transfers'] ?? [] as $priorScope => $prior) {
            if ($prior['test'] !== $test || $prior['parent'] !== $parent || $prior['id'] !== $id
                || $prior['company'] !== $grant['company'] || $prior['user'] !== $grant['user']) continue;
            if (!self::valid($prior) || (isset($prior['target']) && $prior['target'] !== $target)) {
                throw new RuntimeException('Transferencia no disponible.');
            }
            // Reuse an existing legacy segment without changing its queue or deadline.
            $key = self::transferKey($prior);
            if ($key === null || !hash_equals((string)$priorScope, self::scope($prior, $key))) {
                throw new RuntimeException('No se pudo recuperar la transferencia.');
            }
            return [$key, (string)$priorScope];
        }
        $grant['target'] = $target;
        $grant['attempt_key'] = 1;
        $key = AttemptMediaKey::obtain($target, self::recoverySecret(), true);
        if ($key === null) throw new RuntimeException('No se pudo iniciar la transferencia.');
        $scope = self::scope($grant, $key);
        $_SESSION['av_transfers'][$scope] = $grant;
        return [$key, $scope];
    }

    private static function scope(array $grant, string $key): string
    {
        return isset($grant['attempt_key'])
            ? hash_hmac('sha256', 'av/segment/v1/' . $grant['id'], $key)
            : hash('sha256', $key);
    }

    // Exclusivo del laboratorio. Material aleatorio de servicio, nunca del navegador.
    private static function recoverySecret(): string
    {
        $envKey = getenv('AV_RECOVERY_KEY');
        $filePath = getenv('AV_RECOVERY_KEY_FILE');
        if ($envKey !== false && $filePath !== false) {
            throw new RuntimeException('Recuperación audiovisual no configurada');
        }
        if ($filePath !== false) {
            if ($filePath === '' || $filePath[0] !== '/') {
                throw new RuntimeException('Recuperación audiovisual no configurada');
            }
            try {
                $contents = @file_get_contents($filePath, false, null, 0, 66);
            } catch (Throwable $exception) {
                $contents = false;
            }
            if (!is_string($contents) || !preg_match('/\A[0-9a-f]{64}\n?\z/', $contents)) {
                throw new RuntimeException('Recuperación audiovisual no configurada');
            }
            $hex = substr($contents, 0, 64);
        } else {
            $hex = (string) $envKey;
        }
        if (!preg_match('/^[0-9a-f]{64}$/D', $hex) || !function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('Recuperación audiovisual no configurada');
        }
        return hex2bin($hex);
    }

    public static function partition(): string
    {
        $user = current_user();
        if (!$user || (int)$user['company_id'] < 1 || (int)$user['id'] < 1) return '';
        return hash_hmac('sha256', 'partition/'.$user['company_id'].'/'.$user['id'], self::recoverySecret());
    }

    private static function rights(): string
    {
        $user = current_user();
        $permissions = current_permissions();
        sort($permissions, SORT_STRING);
        return hash('sha256', json_encode([$user['role'], $user['profile_id'], $permissions], JSON_THROW_ON_ERROR));
    }

    // Sobre autenticado de una única evidencia. No contiene cookie, sesión, contraseña ni secreto de sesión.
    public static function envelope(string $key, string $scope): string
    {
        $grant = $_SESSION['av_transfers'][$scope] ?? null;
        if (!$grant || !hash_equals($scope, self::scope($grant, $key)) || self::partition() === '') throw new RuntimeException('Sin vínculo audiovisual');
        if (!hash_equals($grant['rights'],self::rights())) throw new RuntimeException('Perfil audiovisual distinto');
        unset($grant['restored'], $grant['pending'], $grant['resolved'], $grant['departure']);
        unset($grant['limit'], $grant['is_extension']);
        $grant['verified'] = self::now();
        // New envelopes only carry an authenticated reference. Legacy queues still need their own key.
        $reference = isset($grant['attempt_key']) ? $scope : base64_encode($key);
        $payload = json_encode([$grant,self::rights(),$reference], JSON_THROW_ON_ERROR);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $wrap = hash_hmac('sha256','envelope/v2/'.self::partition(),self::recoverySecret(),true);
        return base64_encode($nonce.sodium_crypto_secretbox($payload,$nonce,$wrap));
    }

    private static function restore(string $envelope, array $user, string $expected, array &$waiting, array &$windows): bool
    {
        if (strlen($envelope)>1200 || self::partition()==='') return false;
        $box = base64_decode($envelope,true);
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (!$box || strlen($box)<=$n+SODIUM_CRYPTO_SECRETBOX_MACBYTES) return false;
        $wrap = hash_hmac('sha256','envelope/v2/'.self::partition(),self::recoverySecret(),true);
        $plain = sodium_crypto_secretbox_open(substr($box,$n),substr($box,0,$n),$wrap);
        if ($plain === false) return false;
        [$g,$rights,$encoded] = json_decode($plain,true,8,JSON_THROW_ON_ERROR);
        if ($g['company']!==(int)$user['company_id'] || $g['user']!==(int)$user['id']
            || !hash_equals(self::rights(),$rights) || !hash_equals($g['rights'],$rights)) return false;
        if (isset($g['attempt_key'])) {
            if ($g['attempt_key'] !== 1 || !isset($g['target'])) return false;
            $scope = $encoded;
        } else {
            $key = base64_decode($encoded,true);
            if (!is_string($key) || strlen($key) !== 32) return false;
            $scope = hash('sha256',$key);
        }
        if (!hash_equals($scope,$expected)) return false;
        $active = $_SESSION['av_transfers'][$scope] ?? null;
        if ($active && self::valid($active)) return true;
        unset($_SESSION['av_transfers'][$scope]);
        $now = self::now();
        if (!is_int($g['verified']) || $g['verified'] > $now) return false;
        $lock = new AssessmentMediaLock($g['test'] ? 'test' : 'evaluation', $g['parent']);
        $row = self::read($g);
        if (!$row || !$row['has_result'] || !$row['logged']
            || !in_array($row['academic'],['completed','expired'],true)) return false;
        if (in_array($row['status'],['processing','saved'],true)) {
            $_SESSION['av_received'][$g['company'].'/'.$g['user']] = true;
            return true;
        }
        if (!in_array($row['status'],['recording','uploading'],true)) return false;
        $target = self::target($g,$row);
        $history = self::history($g,$target);
        // El primer instante verificado queda fijado por evidencia, incluso entre pestañas.
        $origin = $history['origin'] ?? $g['origin'] ?? $g['verified'];
        if (!is_int($origin) || $origin > $now) return false;
        if ($history['origin'] === null && !self::audit($g,'media_interruption',[
            'origin'=>$origin, 'basis'=>'last_verified_session', 'review_required'=>true])) return false;
        $g['origin'] = $origin;
        $hard = $origin + self::MAX_SECONDS;
        $g['limit'] = $hard;
        if ($now >= $hard || $now >= $origin + self::RECOVERY_SECONDS || $history['requested']) {
            if (!$history['requested'] && !self::audit($g,'media_extension_needed',[
                'origin'=>$origin,'scope'=>$scope,'target'=>$target,'review_required'=>true])) return false;
            $g['target'] = $target;
            $g['limit'] = min($hard,$history['until']);
            $g['is_extension'] = true;
            if ($g['limit'] <= $now || $history['scope'] !== $scope) {
                $waiting[$scope] = max(0,$hard-$now);
                $windows[$scope] = self::displayWindow($g,$row,true);
                return false;
            }
        }
        $g['pending'] = $history['pending'];
        if (!isset($g['attempt_key'])) $g['restored'] = $encoded;
        $_SESSION['av_transfers'][$scope] = $g;
        return true;
    }

    private static function history(array $g,array $target): array
    {
        $test=$g['test'];
        $table=$test?'test_audio_visual_risk_events':'evaluation_survey_media_risk_events';
        $column=$test?'session_id':'attempt_id';
        $rows=database($test?'tests':'evaluaciones_encuestas')->fetchAll(
            "SELECT event_type,metadata FROM $table WHERE $column=? AND evidence_id=? AND event_type IN
             ('media_transfer_pending','media_exit_requested','media_interruption','media_extension_needed','media_extension_granted')
             ORDER BY id",[$g['parent'],$g['id']]);
        return self::summarize($g,$target,$rows);
    }

    private static function summarize(array $g,array $target,array $rows): array
    {
        $state=['origin'=>null,'pending'=>false,'requested'=>false,'scope'=>null,'until'=>0,'departed'=>false];
        foreach ($rows as $row) {
            $data=json_decode((string)$row['metadata'],true);
            switch ($row['event_type']) {
                case 'media_transfer_pending': $state['pending']=true; break;
                case 'media_exit_requested': $state['departed']=true;
                case 'media_interruption': $state['origin'] ??= $data['origin'] ?? null; break;
                case 'media_extension_needed':
                    if (($data['origin']??null)===$state['origin'] && ($data['target']??null)===$target) {
                        $state['requested']=true;
                        $state['scope'] ??= $data['scope']??null;
                    }
                    break;
                case 'media_extension_granted':
                    if ($state['requested'] && $state['scope'] && ($data['decision']??null)==='granted'
                        && ($data['scope']??null)===$state['scope'] && ($data['origin']??null)===$state['origin']
                        && ($data['target']??null)===$target && ($data['process']??null)===$target['process']
                        && ($data['company']??null)===$g['company'] && ($data['actor']??0)>0
                        && ($data['at']??0)>=$state['origin']+self::RECOVERY_SECONDS
                        && ($data['minutes']??0)>0 && ($data['until']??0)===$data['at']+$data['minutes']*60
                        && $data['until']<=$state['origin']+self::MAX_SECONDS) {
                        $state['until']=max($state['until'],$data['until']);
                    }
                    break;
            }
        }
        return $state;
    }

    /** La misma comprobación se repite al mostrar y al otorgar. No devuelve medios. */
    private static function extensionCase(bool $test,int $parent): ?array
    {
        $actor = current_user();
        $company = (int)($actor['company_id'] ?? 0);
        if (!self::enabled() || !$actor || $company < 1 || $parent < 1
            || !in_array($actor['role'],['admin','company_admin'],true) || !has_result_access()
            || (!$test && !has_permission('manage_evaluation_surveys'))) return null;
        $result = $test ? (new TestSessionModel())->findForAdmin($parent)
            : (new EvaluationSurveyAttemptModel())->findAttemptForCompany($parent,$company);
        $process = (int)($result['process_id'] ?? 0);
        $user = (int)($result['user_id'] ?? 0);
        if (!$result || $process < 1 || $user < 1 || $user === (int)$actor['id']
            || (!$test && ($result['form_type'] ?? '') !== 'assessment')
            || !in_array($result['status'],['completed','expired'],true)) return null;
        $processes = new TestProcessModel();
        $record = $processes->find($process);
        if (!$record || (int)$record['company_id'] !== $company || $record['status']==='cancelled'
            || !$processes->can($actor,$process,'manage_process_settings')
            || !$processes->can($actor,$process,'view_process_results')) return null;
        if (!database('core')->fetch('SELECT id FROM users WHERE id=? AND company_id=? AND is_active=1',[$user,$company])) return null;
        $e = $test ? (new TestMediaEvidenceModel())->evidenceForSession($parent)
            : (new EvaluationSurveyMediaEvidenceModel())->evidenceForAttempt($parent);
        if (!$e || (int)$e['user_id']!==$user || !in_array($e['status'],['recording','uploading'],true)) return null;
        $g = ['test'=>$test,'id'=>(int)$e['id'],'parent'=>$parent,'user'=>$user,'company'=>$company];
        $row = self::read($g);
        if (!$row || !$row['logged'] || !$row['has_result'] || !in_array($row['status'],['recording','uploading'],true)) return null;
        $target=self::target($g,$row);
        if ($target['process']!==$process || $target['activity']<1
            || $target['activity']!==(int)$result[$test?'instrument_id':'form_id']) return null;
        $h = self::history($g,$target);
        $origin = $h['origin'];
        if (!is_int($origin) || !$h['requested'] || !$h['pending'] || !$h['scope']
            || self::now() < $origin+self::RECOVERY_SECONDS || self::now() >= $origin+self::MAX_SECONDS) return null;
        return ['grant'=>$g,'target'=>$target,'actor'=>(int)$actor['id'],'process'=>$process,'origin'=>$origin,
            'scope'=>$h['scope'],'previous'=>$h['until'],'departure'=>$h['departed']];
    }

    public static function extensionView(bool $test,int $parent): ?array
    {
        $case = self::extensionCase($test,$parent);
        if (!$case) return null;
        $now = self::now();
        $end = $case['origin']+self::MAX_SECONDS;
        $minutes = intdiv($end-$now,60);
        $open = $case['previous']>$now;
        return ['target'=>$case['target'],'token'=>!$open && $minutes>0 ? encrypt_payload($case,'av-extension/v1') : null,
            'active'=>$open ? date('d/m/Y H:i:s T',$case['previous']) : null,
            'maximum'=>$minutes,'deadline'=>date('d/m/Y H:i:s T',$end),'departure'=>$case['departure']];
    }

    public static function extend(): void
    {
        require_auth();
        verify_csrf();
        header('Cache-Control: no-store');
        $case = null;
        try {
            if (is_string($_POST['case'] ?? null)) $case=decrypt_payload($_POST['case'],'av-extension/v1');
        } catch (RuntimeException $ex) {
            $case=null;
        }
        if (!$case || !is_bool($case['grant']['test'] ?? null) || (int)($case['grant']['parent'] ?? 0)<1
            || $case['actor']!==(int)current_user()['id']) {
            platform_error(403,'Solicitud de prórroga no disponible.');
            return;
        }
        $test=$case['grant']['test'];
        $parent=(int)$case['grant']['parent'];
        $lock=new AssessmentMediaLock($test?'test':'evaluation',$parent);
        $current=self::extensionCase($test,$parent);
        if (!$current || $case!==$current) {
            platform_error(409,'La solicitud ha cambiado o ya no está disponible. Revisa el resultado.');
            return;
        }
        $minutes=filter_input(INPUT_POST,'minutes',FILTER_VALIDATE_INT);
        $reason=is_string($_POST['reason']??null)?trim($_POST['reason']):'';
        $now=self::now();
        $end=$case['origin']+self::MAX_SECONDS;
        $url=route_url($test?'test-session.result':'evaluation-surveys.attempt.result',$parent);
        if (($_POST['media_only']??'')==='1') $url.=(str_contains($url,'?')?'&':'?').'media_only=1';
        if ($case['previous']>$now || !$minutes || $minutes<1 || $minutes>intdiv($end-$now,60)
            || $reason==='' || !preg_match('/\S/u',$reason) || mb_strlen($reason)>240) {
            flash('warning','Indica un motivo y una duración en minutos completos dentro del plazo disponible.');
            redirect($url);
            return;
        }
        $until=$now+$minutes*60;
        if (!self::audit($case['grant'],'media_extension_granted',[
            'decision'=>'granted','actor'=>$case['actor'],'company'=>$case['grant']['company'],
            'process'=>$case['process'],'target'=>$case['target'],'origin'=>$case['origin'],'scope'=>$case['scope'],
            'at'=>$now,'minutes'=>$minutes,'until'=>$until,'reason'=>$reason,'review_required'=>true])) {
            platform_error(409,'No se pudo registrar la decisión.');
            return;
        }
        flash('success','Prórroga de envío registrada. La evaluación sigue cerrada.');
        redirect($url);
    }

    /** Lectura para Consultar Usuario. Solo devuelve estados, nunca material o respuestas. */
    public static function lookupStatuses(array $assignments,int $uid,int $company): array
    {
        $actor=current_user();
        if (!self::enabled() || !is_company_admin_user() || !$actor || !has_result_access()
            || !has_permission('view_company_client_portal') || $company<1 || (int)$actor['company_id']!==$company
            || $uid<1 || $uid===(int)$actor['id']) return [];
        $processes=new TestProcessModel();
        $allowed=$ids=$output=[];
        foreach ($assignments as $a) {
            $pid=(int)$a['process_id'];
            $id=(int)$a['record_id'];
            $type=$a['activity_type'];
            if ($pid<1 || $id<1 || !in_array($a['status'],['completed','expired'],true)
                || !in_array($type,['test','evaluation'],true)
                || ($type==='evaluation' && !has_permission('manage_evaluation_surveys'))) continue;
            if (!isset($allowed[$pid])) {
                $process=$processes->find($pid);
                $allowed[$pid]=$process && (int)$process['company_id']===$company && $process['status']!=='cancelled'
                    && $processes->can($actor,$pid,'manage_process_settings')
                    && $processes->can($actor,$pid,'view_process_results');
            }
            if ($allowed[$pid]) $ids[$type][$id]=$pid;
        }
        foreach ($ids as $type=>$parents) {
            $test=$type==='test';
            $column=$test?'session_id':'attempt_id';
            $main=$test?'test_sessions':'evaluation_survey_attempts';
            $media=$test?'test_media_evidence':'evaluation_survey_media_evidence';
            $events=$test?'test_audio_visual_risk_events':'evaluation_survey_media_risk_events';
            $field=$test?'instrument_id':'form_id';
            $filter=$test?'':' JOIN evaluation_survey_forms f ON f.id=a.form_id AND f.company_id=? AND f.form_type=\'assessment\'';
            $params=$test?[]:[$company];
            $marks=implode(',',array_fill(0,count($parents),'?'));
            $sql="SELECT a.id AS parent,a.process_id,a.$field AS activity_id,e.id,e.status,e.processing_status,r.event_type,r.metadata
                FROM $main a $filter
                JOIN $media e ON e.$column=a.id AND e.user_id=a.user_id AND e.$field=a.$field
                LEFT JOIN $events r ON r.$column=a.id AND r.evidence_id=e.id
                    AND r.event_type IN ('media_transfer_pending','media_exit_requested','media_interruption','media_extension_needed','media_extension_granted')
                WHERE a.user_id=? AND a.id IN ($marks) AND a.status IN ('completed','expired')
                    AND NOT EXISTS (SELECT 1 FROM $media n WHERE n.$column=a.id AND n.segment_number>e.segment_number)
                ORDER BY a.id,r.id";
            $rows=database($test?'tests':'evaluaciones_encuestas')->fetchAll($sql,array_merge($params,[$uid],array_keys($parents)));
            $groups=[];
            foreach ($rows as $row) {
                $parent=(int)$row['parent'];
                if (($parents[$parent]??null)===(int)$row['process_id']) $groups[$parent][]=$row;
            }
            foreach ($groups as $parent=>$rowsForAttempt) {
                $row=$rowsForAttempt[0];
                $g=['test'=>$test,'company'=>$company,'user'=>$uid,'parent'=>$parent,'id'=>(int)$row['id']];
                $h=self::summarize($g,self::target($g,$row),$rowsForAttempt);
                $state=match ($row['status']) {
                    'processing'=>self::processingLabel($row),'saved'=>'Recibida',
                    'recording','uploading'=>'Envío pendiente',default=>'Requiere revisión',
                };
                $link=null;
                if (in_array($row['status'],['recording','uploading'],true) && $h['pending'] && $h['requested']
                    && $h['scope'] && is_int($h['origin']) && self::now()>=$h['origin']+self::RECOVERY_SECONDS) {
                    $remaining=$h['origin']+self::MAX_SECONDS-self::now();
                    $state=$h['until']>self::now()?'Envío pendiente con prórroga vigente':
                        ($remaining>=60?'Envío pendiente de autorización':'Plazo agotado, requiere revisión');
                    if ($remaining>=60 && $h['until']<=self::now()) {
                        $url=route_url($test?'test-session.result':'evaluation-surveys.attempt.result',$parent);
                        $link=$url.(str_contains($url,'?')?'&':'?').'media_only=1';
                    }
                }
                $output[$type][$parent]=['state'=>$state,'url'=>$link];
            }
        }
        return $output;
    }

    private static function audit(array $g,string $type,array $data): bool
    {
        $model=$g['test']?new TestMediaEvidenceModel():new EvaluationSurveyMediaEvidenceModel();
        return $model->recordRisk($g['parent'],$g['user'],$type,'attention',null,$data,$g['id']);
    }

    private static function valid(array $grant): bool
    {
        return hash_equals($grant['rights'],self::rights()) && empty($grant['departure'])
            && (!isset($grant['limit']) || self::now() < $grant['limit']);
    }

    public static function accepts(bool $test,int $parent,int $id): bool
    {
        if (!self::enabled()) return true;
        $u=current_user();
        foreach ($_SESSION['av_transfers'] ?? [] as $g) {
            if ($g['test']===$test && $g['parent']===$parent && $g['id']===$id
                && $g['user']===(int)$u['id'] && $g['company']===(int)$u['company_id'] && self::valid($g)) {
                return !isset($g['target']) || self::read($g)!==null;
            }
        }
        return false;
    }

    // El servidor mantiene los permisos y plazos. Esta proyección solo informa al titular.
    private static function displayWindow(array $grant, array $row, bool $waiting = false): array
    {
        $window = ['name'=>($grant['test'] ? 'Test · ' : 'Evaluación · ') . $row['activity_name']];
        if (!isset($grant['origin'])) return $window;
        $now = self::now();
        $hard = $grant['origin'] + self::MAX_SECONDS;
        $auto = $grant['origin'] + self::RECOVERY_SECONDS;
        $window['max'] = max(0, $hard - $now);
        $window['auto'] = max(0, $auto - $now);
        if ($waiting) {
            $window['waiting'] = true;
        } elseif (isset($grant['limit']) && (!empty($grant['is_extension']) || $grant['limit'] < $hard)) {
            $window['extension'] = max(0, $grant['limit'] - $now);
        }
        return $window;
    }

    private static function remaining(array $g): int
    {
        return max(0, self::MAX_SECONDS - (self::now() - ($g['origin'] ?? self::now())));
    }

    /** Incluido en el POST académico. No consulta ni espera al receptor multimedia. */
    public static function academicReceipt(bool $test, int $parent): array
    {
        if (!self::enabled()) return [];
        $user = current_user();
        $sql = $test
            ? 'SELECT s.id FROM test_sessions s JOIN test_processes p ON p.id=s.process_id
               WHERE s.id=? AND s.user_id=? AND p.company_id=? AND s.completed_at IS NOT NULL
               AND s.score_summary IS NOT NULL AND s.status IN (\'completed\',\'expired\')'
            : 'SELECT a.id FROM evaluation_survey_attempts a JOIN evaluation_survey_forms f ON f.id=a.form_id
               WHERE a.id=? AND a.user_id=? AND f.company_id=? AND a.completed_at IS NOT NULL
               AND (f.form_type<>\'assessment\' OR a.final_score IS NOT NULL)
               AND a.status IN (\'completed\',\'expired\')';
        $db = database($test ? 'tests' : 'evaluaciones_encuestas');
        return ['result_verified'=>(bool) $db->fetch($sql,[$parent,(int)$user['id'],(int)$user['company_id']])];
    }


    private static function target(array $g,array $row): array
    {
        return ['company'=>$g['company'],'process'=>(int)$row['process_id'],
            'kind'=>$g['test']?'test':'evaluation','activity'=>(int)$row['activity_id'],
            'participant'=>$g['user'],'attempt'=>$g['parent'],'evidence'=>$g['id']];
    }

    private static function read(array $grant): ?array
    {
        $row=self::currentRecord($grant);
        if (!$row || (isset($grant['target']) && self::target($grant,$row)!==$grant['target'])) return null;
        return $row;
    }

    private static function currentRecord(array $grant): ?array
    {
        $id = $grant['id'];
        $parent = $grant['parent'];
        $uid = $grant['user'];
        $company = $grant['company'];
        if ($grant['test']) {
            return database('tests')->fetch(
                "SELECT e.status, e.uploaded_bytes, s.status AS academic, s.process_id, s.instrument_id AS activity_id, i.name AS activity_name,
                    (s.completed_at IS NOT NULL AND s.score_summary IS NOT NULL) AS has_result,
                    EXISTS (SELECT 1 FROM test_activity_events a WHERE a.session_id=s.id
                        AND a.event_type IN ('evaluation_submitted','evaluation_submitted_incomplete','evaluation_expired')) AS logged
                 FROM test_media_evidence e JOIN test_sessions s ON s.id=e.session_id AND s.user_id=e.user_id
                 JOIN test_processes p ON p.id=s.process_id
                 JOIN test_instruments i ON i.id=s.instrument_id AND i.id=e.instrument_id
                 WHERE e.id=? AND s.id=? AND s.user_id=? AND p.company_id=? AND s.status<>'cancelled'
                   AND COALESCE(s.control_mode,i.control_mode)='supervised_audio_visual'
                   AND NOT EXISTS (SELECT 1 FROM test_media_evidence n WHERE n.session_id=s.id AND n.segment_number>e.segment_number)",
                 [$id,$parent,$uid,$company]);
        }
        return database('evaluaciones_encuestas')->fetch(
            "SELECT e.status, e.uploaded_bytes, a.status AS academic, a.process_id, a.form_id AS activity_id, f.title AS activity_name,
                (a.completed_at IS NOT NULL AND (f.form_type<>'assessment' OR a.final_score IS NOT NULL)) AS has_result,
                EXISTS (SELECT 1 FROM evaluation_survey_activity_events c WHERE c.attempt_id=a.id
                    AND c.event_type IN ('attempt_completed','attempt_expired')) AS logged
             FROM evaluation_survey_media_evidence e
             JOIN evaluation_survey_attempts a ON a.id=e.attempt_id AND a.user_id=e.user_id
             JOIN evaluation_survey_forms f ON f.id=a.form_id AND f.id=e.form_id
             WHERE e.id=? AND a.id=? AND a.user_id=? AND f.company_id=? AND a.control_mode='supervised_audio_visual'
               AND NOT EXISTS (SELECT 1 FROM evaluation_survey_media_evidence n WHERE n.attempt_id=a.id AND n.segment_number>e.segment_number)",
             [$id,$parent,$uid,$company]);
    }

    /** Run only on the media worker once the rollback window is closed. No access to key bytes. */
    public static function retireBatch(bool $test, int &$cursor, int $batch): int
    {
        if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'local' || getenv('AV_KEY_RETIREMENT') !== '1') return 0;
        $db = database($test ? 'tests' : 'evaluaciones_encuestas');
        $keys = $test ? 'test_attempt_media_keys' : 'evaluation_survey_attempt_media_keys';
        $limit = min(25, max(1, $batch));
        $items = $db->fetchAll("SELECT attempt_id,company_id,user_id,activity_id,process_id
            FROM $keys WHERE attempt_id>? AND key_version=1 ORDER BY attempt_id LIMIT $limit", [$cursor]);
        $removed = 0;
        foreach ($items as $item) {
            $cursor = (int)$item['attempt_id'];
            $removed += self::retireOne($db, $test, $keys, $item);
        }
        if (count($items) < $limit) $cursor = 0;
        return $removed;
    }

    private static function retireOne(Database $db, bool $test, string $keys, array $item): int
    {
        $parent = (int)$item['attempt_id'];
        $attempts = $test ? 'test_sessions' : 'evaluation_survey_attempts';
        $media = $test ? 'test_media_evidence' : 'evaluation_survey_media_evidence';
        $field = $test ? 'session_id' : 'attempt_id';
        return $db->transaction(static function (Database $db) use ($test,$keys,$item,$parent,$attempts,$media,$field): int {
            // Lock the academic attempt and all its segments before resolving the latest binding.
            $attempt = $db->fetch("SELECT status FROM $attempts WHERE id=? AND status IN ('completed','expired') FOR UPDATE", [$parent]);
            if (!$attempt || !in_array($attempt['status'], ['completed','expired'], true)) return 0;
            $segments = $db->fetchAll("SELECT id,status,processing_status,uploaded_bytes,file_size,sha256,processed_at
                FROM $media WHERE $field=? ORDER BY segment_number DESC FOR UPDATE", [$parent]);
            if (!$segments) return 0;
            $last = array_shift($segments);
            foreach ($segments as $segment) {
                if ($segment['status'] !== 'saved' || $segment['processing_status'] !== 'completed'
                    || !$segment['processed_at'] || (int)$segment['file_size'] < 1
                    || (int)$segment['file_size'] !== (int)$segment['uploaded_bytes']
                    || !preg_match('/^[0-9a-f]{64}$/D', (string)$segment['sha256'])) return 0;
            }
            $g = ['test'=>$test, 'parent'=>$parent, 'id'=>(int)$last['id'],
                'user'=>(int)$item['user_id'], 'company'=>(int)$item['company_id']];
            $row = self::read($g);
            if (!$row || !$row['has_result'] || !$row['logged']
                || (int)$row['activity_id'] !== (int)$item['activity_id']
                || (int)$row['process_id'] !== (int)$item['process_id']) return 0;
            if ($last['status'] === 'saved') {
                if ($last['processing_status'] !== 'completed' || !$last['processed_at']
                    || (int)$last['file_size'] < 1 || (int)$last['file_size'] !== (int)$last['uploaded_bytes']
                    || !preg_match('/^[0-9a-f]{64}$/D', (string)$last['sha256'])) return 0;
                $captures = $test ? 'test_screen_captures' : 'evaluation_survey_screen_captures';
                $set = $db->fetch("SELECT COUNT(*) AS n, MAX(capture_number)-MIN(capture_number)+1 AS span,
                    SUM(event_type='assessment_finished') AS finished FROM $captures WHERE $field=? AND evidence_id=?",
                    [$parent,$last['id']]);
                if (!$set || (int)$set['finished'] !== 1 || (int)$set['n'] !== (int)$set['span']) return 0;
            } else {
                if (!in_array($last['status'], ['recording','uploading'], true)
                    || $last['processing_status'] !== 'not_queued') return 0;
                $history = self::history($g, self::target($g, $row));
                $origin = $history['origin'];
                if (!$history['pending'] || !is_int($origin) || $origin <= 0
                    || self::now() < $origin + self::MAX_SECONDS || self::now() < $history['until']) return 0;
            }
            // A second worker or a repeated pass must be a no-op.
            return $db->execute("DELETE FROM $keys WHERE attempt_id=? AND company_id=? AND user_id=?
                AND process_id=? AND activity_id=? AND key_version=1", [$parent,$g['company'],$g['user'],
                    $item['process_id'],$item['activity_id']]);
        });
    }

    public static function completeSet(bool $test,int $parent,int $id): bool
    {
        if (!self::enabled()) return true;
        $total = filter_input(INPUT_POST,'chunks_total',FILTER_VALIDATE_INT);
        $captures = filter_input(INPUT_POST,'captures_total',FILTER_VALIDATE_INT);
        if (!$total || $total<1 || !$captures || $captures<1) return false;
        $user = current_user();
        foreach (($_SESSION['av_transfers'] ?? []) as $grant) {
            if ($grant['test'] !== $test || $grant['parent'] !== $parent || $grant['id'] !== $id
                || $grant['user'] !== (int)$user['id'] || $grant['company'] !== (int)$user['company_id']
                || !self::valid($grant)) continue;
            $row = self::read($grant);
            if (!$row || !$row['has_result'] || !$row['logged']
                || !in_array($row['academic'],['completed','expired'],true)) return false;
            $db = database($test?'tests':'evaluaciones_encuestas');
            $table = $test?'test_screen_captures':'evaluation_survey_screen_captures';
            $column = $test?'session_id':'attempt_id';
            $stored = $db->fetch("SELECT COUNT(*) AS n, MAX(capture_number)-MIN(capture_number)+1 AS span,
                SUM(event_type='assessment_finished') AS finished FROM $table WHERE $column=? AND evidence_id=?",[$parent,$id]);
            return $stored && (int)$stored['n']===$captures && (int)$stored['span']===$captures
                && (int)$stored['finished']===1;
        }
        return false;
    }

    private static function transferKey(array $g): ?string
    {
        if (isset($g['attempt_key'])) {
            return AttemptMediaKey::obtain($g['target'], self::recoverySecret(), false);
        }
        if (isset($g['restored'])) return base64_decode($g['restored'],true) ?: null;
        if (empty($_SESSION['av_secret'])) return null;
        $context = implode('/', [$g['company'],$g['user'],$g['test'] ? 'test' : 'evaluation',$g['parent'],$g['id']]);
        return hash_hmac('sha256', $context, $_SESSION['av_secret'], true);
    }

    public static function status(): void
    {
        require_auth();
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        if (!self::enabled() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(404);
            echo '{"ok":false}';
            return;
        }
        verify_csrf();
        $user = current_user();
        // Esta lectura no escribe ni renueva la sesión PHP. Solo conserva la referencia
        // de los envíos del titular que siguen abiertos en esta sesión autenticada.
        if (($_POST['operation'] ?? '') === 'media-proof') {
            if (!session_abort()) throw new RuntimeException('Estado de sesión no disponible');
            $proofs = [];
            foreach (($_SESSION['av_transfers'] ?? []) as $scope=>$g) {
                if ($g['user'] !== (int)$user['id'] || $g['company'] !== (int)$user['company_id']
                    || !self::valid($g) || !empty($g['resolved'])) continue;
                $row = self::read($g);
                if (!$row || !in_array($row['status'],['recording','uploading'],true)) continue;
                $key = self::transferKey($g);
                if ($key !== null && hash_equals($scope,self::scope($g,$key))) {
                    $proofs[$scope] = ['recovery'=>self::envelope($key, $scope),'keep'=>self::remaining($g),'send'=>isset($g['limit'])?$g['limit']-self::now():null];
                }
            }
            echo json_encode(['ok'=>true,'partition'=>self::partition(),'proofs'=>$proofs],JSON_THROW_ON_ERROR);
            return;
        }
        $jobs = [];
        $viewer = ((int)$user['company_id']).'/'.((int)$user['id']);
        $unavailable = false;
        $finished = [];
        $waiting = [];
        $windows = [];
        $envelopes = $_POST['recover'] ?? [];
        if (!is_array($envelopes)) $unavailable = true;
        else foreach ($envelopes as $scope=>$value) {
            if (!is_string($value) || !is_string($scope) || !preg_match('/^[0-9a-f]{64}$/D',$scope)
                || !self::restore($value,$user,$scope,$waiting,$windows)) {
                $unavailable = true;
            } elseif (!isset($_SESSION['av_transfers'][$scope])) {
                $finished[] = $scope;
            }
        }
        foreach (($_SESSION['av_transfers'] ?? []) as $scope => $grant) {
            if ($grant['user'] !== (int) $user['id'] || $grant['company'] !== (int) $user['company_id']) continue;
            if (!self::valid($grant) || (!isset($grant['attempt_key']) && !isset($grant['restored']) && empty($_SESSION['av_secret']))) {
                $unavailable = true;
                continue;
            }
            $row = self::read($grant);
            if (!$row) {
                $unavailable = true;
                continue;
            }
            $test = $grant['test'];
            $parent = $grant['parent'];
            $id = $grant['id'];
            $closed = in_array($row['academic'], ['completed','expired'], true);
            $ready = $closed && $row['has_result'] && $row['logged'];
            if ($ready && in_array($row['status'], ['processing','saved'], true)) {
                // Solo se conserva un indicador agregado para esta sesión y empresa.
                $_SESSION['av_received'][$viewer] = true;
                $finished[] = $scope;
                unset($_SESSION['av_transfers'][$scope]);
                continue;
            }
            $key = self::transferKey($grant);
            if ($key === null || !hash_equals($scope, self::scope($grant,$key))) {
                $unavailable = true;
                continue;
            }
            if ($ready && empty($grant['pending'])) {
                $model = $test ? new TestMediaEvidenceModel() : new EvaluationSurveyMediaEvidenceModel();
                if ($model->recordRisk($parent,$grant['user'],'media_transfer_pending','info',null,
                    ['source'=>'server','review_required'=>true],$id)) {
                    $_SESSION['av_transfers'][$scope]['pending'] = true;
                }
            }
            if ($ready && ($_POST['departure'] ?? '') === 'confirmed' && empty($grant['departure'])) {
                $model = $test ? new TestMediaEvidenceModel() : new EvaluationSurveyMediaEvidenceModel();
                if ($model->recordRisk($parent,$grant['user'],'media_exit_requested','attention',null,
                    ['source'=>'confirmed_logout','review_required'=>true,'incomplete_at_exit'=>true,'origin'=>$grant['origin']??self::now()],$id)) {
                    $_SESSION['av_transfers'][$scope]['departure'] = true;
                }
            }
            $prefix = $test ? 'test-session.media-' : 'evaluation-surveys.attempt.media.';
            $windows[$scope] = self::displayWindow($grant,$row);
            $jobs[] = ['evidence_id'=>$id, 'closed'=>$closed, 'ready'=>$ready,
                'state'=>$row['status'], 'scope'=>$scope, 'key'=>base64_encode($key), 'recovery'=>self::envelope($key, $scope),
                'keep'=>self::remaining($grant),'send'=>isset($grant['limit'])?$grant['limit']-self::now():null,
                'offset'=>(int) $row['uploaded_bytes'],
                'mediaChunkUrl'=>route_url($prefix.'chunk',$parent),
                'mediaScreenshotUrl'=>route_url($prefix.'screenshot',$parent),
                'mediaFinalizeUrl'=>route_url($prefix.'finalize',$parent)];
        }
        echo json_encode(['ok'=>true,'jobs'=>$jobs,'windows'=>$windows,'waiting'=>$waiting,'finished'=>$finished,'partition'=>self::partition(),'received'=>!empty($_SESSION['av_received'][$viewer]),'unavailable'=>$unavailable], JSON_THROW_ON_ERROR);
    }

    public static function resolved(bool $test, int $parent, int $id): void
    {
        if (!self::enabled()) return;
        foreach (($_SESSION['av_transfers'] ?? []) as $scope=>$grant) {
            if ($grant['test'] !== $test || $grant['parent'] !== $parent || $grant['id'] !== $id
                || !empty($grant['resolved'])) continue;
            if (empty($grant['pending'])) continue;
            $model = $test ? new TestMediaEvidenceModel() : new EvaluationSurveyMediaEvidenceModel();
            if ($model->recordRisk($parent,$grant['user'],'media_transfer_received','info',null,
                ['source'=>'server','review_required'=>false],$id)) {
                $_SESSION['av_transfers'][$scope]['resolved'] = true;
            }
        }
    }

    public static function processingLabel(array $evidence): string
    {
        if (($evidence['status'] ?? '') !== 'processing') return '';
        return ($evidence['processing_status'] ?? '') === 'failed'
            ? 'Entrega recibida. Procesamiento fallido. Requiere revisión administrativa.'
            : 'Entrega recibida. Procesamiento interno en curso.';
    }

    /** Alerta interna derivada del registro de evidencia. No altera el resultado. */
    public static function notice(array $evidence, string $academic): string
    {
        if (!self::enabled() || !in_array($academic,['completed','expired'],true)) return '';
        $state = $evidence['status'] ?? '';
        if ($state === 'saved') return 'Entrega audiovisual completa. Sin pendiente de envío.';
        if ($state === 'processing') return self::processingLabel($evidence);
        if ($state === 'failed') return 'Incidencia técnica audiovisual. Revisar la evidencia sin modificar el resultado.';
        return 'Evidencia pendiente de revisión. Consulta las señales de salida. Sin confirmación expresa, toda interrupción queda sin causa atribuida.';
    }
}
