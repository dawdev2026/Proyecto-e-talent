<?php
declare(strict_types=1);

final class JointRemovalBlocked extends RuntimeException {}

/** Exclusivamente para los controladores administrativos después de los permisos de ruta y CSRF. */
final class JointRemoval
{
    private const LABELS = [
        'company'=>'Eliminar empresa y sus datos vinculados',
        'cleanup'=>'Eliminar únicamente los usuarios de prueba y sus datos vinculados',
        'participant'=>'Quitar participante del proceso',
        'participants'=>'Quitar a todos los participantes del proceso',
        'process'=>'Eliminar proceso sin resultados',
        'form'=>'Eliminar formulario y sus intentos',
        'clear'=>'Limpiar todos los resultados y asignaciones de tests',
        'move'=>'Reasignar participante y retirar los tests del proceso de origen',
    ];

    private ?CompanyDeletionService $companyRemoval=null;
    private Database $db;
    private string $core;
    private string $eval;
    private array $actor;
    private array $rows = [];
    private array $totals = [];
    private array $selection = [];
    private string $scope = '';
    private string $suffix = '';

    private function __construct(private string $action, private int $id, private int $user, private int $destination)
    {
        $this->actor = current_user() ?: [];
        $this->db = database('tests');
        $this->core = database_identifier('core') . '.';
        $this->eval = database_identifier('evaluaciones_encuestas') . '.';
    }

    public static function handle(string $action, int $id, int $user, string $back, string $done,
        array $fields = [], ?Closure $original = null): void
    {
        $self = new self($action,$id,$user,(int)($fields['target_process_id'] ?? 0));
        try {
            $self->review($back,$fields,$original);
        } catch (JointRemovalBlocked $reason) {
            $self->flagCompanyReview();
            $self->record('detenida',false);
            flash('warning',$reason->getMessage());
            redirect($back);
        } catch (AttemptResetReview $reason) {
            $self->flagCompanyReview();
            $self->record('revisión', false);
            flash('joint_removal_review','Revisión necesaria. No se confirmó la operación completa. No la repitas hasta conciliar los datos y archivos.');
            redirect($back);
        } catch (Throwable $reason) {
            $self->flagCompanyReview();
            $self->record('interrumpida', false);
            error_log('Revisión conjunta interrumpida en ' . $action . ' ' . get_class($reason) . ' ' . $reason->getLine());
            flash('warning','No se completó la operación. Revisa el inventario, los permisos y el almacenamiento.');
            redirect($back);
        }
        flash('success','Se completó la operación confirmada para la selección revisada.');
        redirect($done);
    }

    /** Solo baja de empresa. Nunca serializar las filas ni las rutas del inventario. */
    private ?int $auditId = null;

    private function selectionDigest(): string
    {
        return hash('sha256',json_encode($this->selection,JSON_THROW_ON_ERROR));
    }

    private function beginCompanyAudit(): void
    {
        if ($this->action !== 'company') return;
        try {
            if ($this->db->pdo()->inTransaction()) throw new LogicException();
            $attempts = [];
            foreach ($this->rows as $position => $row) {
                $files = [];
                foreach ($this->selection['attempts'][$position][1]['storage'][1] as $relative => $info) {
                    $files[] = [hash('sha256', (string)$relative), (int)$info[0]];
                }
                $attempts[] = [
                    'module'=>$row['test'] ? 'test' : 'evaluation',
                    'attempt'=>(int)$row['id'], 'process'=>(int)$row['process'],
                    'activity'=>(int)$row['activity'], 'files'=>$files,
                ];
            }
            $attachments = [];
            foreach ($this->selection['attachments'] as $relative => $info) {
                $attachments[] = [hash('sha256', (string)$relative), (int)$info['size'], $info['sha']];
            }
            $branding = [];
            foreach ($this->selection['branding'] as $relative => $info) {
                $branding[] = [hash('sha256', (string)$relative), (int)$info[0]];
            }
            $inventory = json_encode(['version'=>1, 'attempts'=>$attempts, 'attachments'=>$attachments,
                'branding'=>$branding], JSON_THROW_ON_ERROR);
            $id = $this->db->insert("INSERT INTO {$this->core}company_removal_audit
                (company_id, actor_id, confirmed_utc, state, selection_sha256, counts_json, inventory_json)
                VALUES (?, ?, UTC_TIMESTAMP(6), 'confirmed', ?, ?, ?)", [
                $this->id, (int)$this->actor['id'], $this->selectionDigest(),
                json_encode($this->totals, JSON_THROW_ON_ERROR), $inventory
            ]);
            if ($id <= 0) throw new LogicException();
            $this->auditId = $id;
        } catch (Throwable $error) {
            throw new AttemptResetReview('No se pudo registrar la confirmación.', 0, $error);
        }
    }

    /** Comparte la transacción que retira las filas. */
    private function markCompanyPending(): void
    {
        if ($this->action !== 'company') return;
        if (!$this->auditId || !$this->db->pdo()->inTransaction() ||
            $this->db->execute("UPDATE {$this->core}company_removal_audit
                SET state='pending', removed_utc=UTC_TIMESTAMP(6)
                WHERE id=? AND company_id=? AND state='confirmed' AND selection_sha256=?",
                [$this->auditId, $this->id, $this->selectionDigest()]) !== 1) {
            throw new AttemptResetReview();
        }
    }

    private function completeCompanyAudit(): void
    {
        if ($this->action !== 'company') return;
        try {
            if (!$this->auditId || $this->db->pdo()->inTransaction() ||
                $this->db->execute("UPDATE {$this->core}company_removal_audit
                    SET state='completed', outcome_utc=UTC_TIMESTAMP(6)
                    WHERE id=? AND company_id=? AND state='pending' AND removed_utc IS NOT NULL",
                    [$this->auditId, $this->id]) !== 1) {
                throw new LogicException();
            }
        } catch (Throwable $error) {
            throw new AttemptResetReview('Verificar constancia de retiro.', 0, $error);
        }
    }

    private function flagCompanyReview(): void
    {
        if (!$this->auditId) return;
        try {
            if ($this->db->pdo()->inTransaction() ||
                $this->db->execute("UPDATE {$this->core}company_removal_audit
                    SET state='review', outcome_utc=UTC_TIMESTAMP(6)
                    WHERE id=? AND company_id=? AND state IN ('confirmed','pending')",
                    [$this->auditId, $this->id]) !== 1) {
                throw new LogicException();
            }
        } catch (Throwable $error) {
            // Sin reintentar la baja. Se conserva la marca inicial o pendiente.
            error_log('Revisión manual de la constancia administrativa de empresa.');
        }
    }

    private function record(string $event, bool $required): void
    {
        $line = json_encode(['time'=>gmdate('c'),'actor'=>(int)($this->actor['id']??0),'action'=>$this->action,
            'scope'=>$this->id,'participant'=>$this->user,'destination'=>$this->destination,'event'=>$event,
            'totals'=>$this->totals,'selection'=>$this->selectionDigest()],JSON_THROW_ON_ERROR) . PHP_EOL;
        if (@file_put_contents(TMP_PATH.'/joint-removal.log',$line,FILE_APPEND|LOCK_EX)!==strlen($line)) {
            error_log('Incidencia de registro administrativo de retiro conjunto ' . $this->action);
            if ($required) throw new AttemptResetReview();
        }
    }

    private function review(string $back, array $fields, ?Closure $original): void
    {
        if ($_SERVER['REQUEST_METHOD']!=='POST' || !isset(self::LABELS[$this->action])
            || !in_array($this->actor['role']??'', ['admin','company_admin'],true)) {
            throw new JointRemovalBlocked('La operación requiere administración autorizada.');
        }
        $token = (string)($_POST['review_token'] ?? '');
        $ticket = $_SESSION['joint_removal'][$token] ?? null;
        unset($_SESSION['joint_removal'][$token]);
        if (($_POST['joint_decision']??'')==='cancel') {
            flash('joint_removal_cancelled','Operación cancelada. Se conservaron todos los datos.');
            redirect($back);
        }
        $hash = $this->inventory(false);
        if (!isset($_POST['review_token'])) {
            $token = bin2hex(random_bytes(24));
            $_SESSION['joint_removal'] = array_slice(array_filter($_SESSION['joint_removal']??[],
                static fn(array $item): bool=>$item['until']>time()),-7,null,true);
            $_SESSION['joint_removal'][$token] = ['until'=>time()+600,'hash'=>$hash];
            header('Cache-Control: no-store');
            echo (new Template(SISTEMA_PATH.'/layouts',SISTEMA_PATH.'/layouts',['appConfig'=>load_config('app')]))
                ->render('joint-removal',['pageTitle'=>'Revisar eliminación','label'=>self::LABELS[$this->action],
                    'scope'=>$this->scope,'totals'=>$this->totals,'items'=>$this->rows,'fields'=>$fields,
                    'token'=>$token,'kind'=>$this->action]);
            exit;
        }
        if (!$ticket || $ticket['until']<=time() || !hash_equals($ticket['hash'],$hash)
            || ($_POST['joint_decision']??'')!=='confirm' || ($_POST['irreversible']??'')!=='yes') {
            throw new JointRemovalBlocked('No se eliminó nada. La selección cambió o la confirmación venció. Vuelve a revisar el inventario.');
        }
        $locks = [];
        foreach ($this->rows as $row) {
            $module = $row['test']?'test':'evaluation';
            $slot = $module . ':' . ($row['id']%4096);
            $locks[$slot] ??= new AssessmentMediaLock($module,$row['id']);
        }
        $this->beginCompanyAudit();
        AttemptResetStorage::group($this->db, function (Database $db, Closure $reserve) use ($hash,$original): void {
            if (!hash_equals($hash,$this->inventory(true))) {
                throw new JointRemovalBlocked('El inventario cambió. No se eliminó nada. Vuelve a revisarlo.');
            }
            $this->record('confirmada',true);
            foreach ($this->rows as $row) $reserve($row['test'],$row['id']);
            if ($this->action==='company') $reserve(null,$this->id,$this->selection['branding'],$this->selection['attachments']);
            $this->apply($original);
            $this->markCompanyPending();
        });
        $this->record('completada',true);
        $this->completeCompanyAudit();
    }

    private function read(string $query,array $args=[]): array
    {
        return $this->db->fetchAll($query.$this->suffix,$args);
    }

    private function ensure(bool $ok): void
    {
        if (!$ok) throw new JointRemovalBlocked('No se eliminó nada. No se pudo comprobar todo el alcance o el inventario. Revisa la selección.');
    }

    private function inventory(bool $locked): string
    {
        $this->suffix=$locked?' FOR UPDATE':'';
        $this->totals=$this->selection=$this->rows=[];
        $id=$this->id;
        $uid=$this->user;
        $actor=(int)$this->actor['id'];
        $company=(int)($this->actor['company_id']??0);
        $global=($this->actor['role']==='admin' && $company===0);
        $core=$this->core;
        $ev=$this->eval;
        $model=new TestProcessModel($this->db);
        $tests=$attempts=[];
        $base='id, user_id, process_id, status, updated_at';
        $ts="SELECT $base, instrument_id AS activity, score_summary IS NOT NULL AS scored FROM test_sessions";
        $es="SELECT $base, form_id AS activity, final_score IS NOT NULL AS scored FROM {$ev}evaluation_survey_attempts";
        if (in_array($this->action,['company','cleanup'],true)) {
            $this->ensure($global && has_permission('manage_companies'));
            $this->companyRemoval=new CompanyDeletionService($this->db,$id,$this->action==='cleanup',$locked);
            [$name,$this->totals,$this->selection,$tests,$attempts]=$this->companyRemoval->inventory($ts,$es);
            $this->scope='Empresa #'.$id.' · '.$name;
        } elseif ($this->action==='clear') {
            $this->ensure($global && has_permission('manage_tests') && has_result_access());
            $this->scope='Todos los tests de todas las empresas del sistema. Las preguntas y los instrumentos se conservan.';
            $tests=$this->read("$ts ORDER BY id");
        } elseif ($this->action==='form') {
            $forms=$this->read("SELECT id,company_id,title,form_type FROM {$ev}evaluation_survey_forms WHERE id=?",[$id]);
            $this->ensure(count($forms)===1 && has_permission('manage_evaluation_surveys')
                && ($global || ($company>0 && (int)$forms[0]['company_id']===$company)));
            $this->scope='Formulario #'.$id.' · '.$forms[0]['title'].' · Empresa #'.($forms[0]['company_id']??'general');
            $this->selection['form']=$forms;
            $this->selection['questions']=$this->read("SELECT id FROM {$ev}evaluation_survey_questions WHERE form_id=? ORDER BY id",[$id]);
            $this->totals['Preguntas']=count($this->selection['questions']);
            $this->selection['options']=$this->read("SELECT o.id FROM {$ev}evaluation_survey_question_options o
                JOIN {$ev}evaluation_survey_questions q ON q.id=o.question_id WHERE q.form_id=? ORDER BY o.id",[$id]);
            $this->totals['Opciones de respuesta']=count($this->selection['options']);
            if ($this->read("SELECT m.id FROM {$ev}evaluation_survey_question_media m
                JOIN {$ev}evaluation_survey_questions q ON q.id=m.question_id WHERE q.form_id=? LIMIT 1",[$id])) {
                throw new JointRemovalBlocked('El formulario tiene archivos de preguntas que pueden estar compartidos. No se eliminó nada. Revisa sus vínculos.');
            }
            $attempts=$this->read("$es WHERE form_id=? ORDER BY id",[$id]);
        } else {
            $this->ensure($id>0 && ($this->action!=='participant'||$uid>0));
            $p=$this->read('SELECT id,company_id,name FROM test_processes WHERE id=?',[$id]);
            $this->ensure(count($p)===1 && ($global||($company>0 && (int)$p[0]['company_id']===$company)));
            $this->scope='Proceso #'.$id.' · '.$p[0]['name'].' · Empresa #'.$p[0]['company_id'];
            $this->selection['process']=$p;
            if ($this->action==='move') {
                $target=$this->read('SELECT id,company_id,name FROM test_processes WHERE id=?',[$this->destination]);
                $this->ensure($uid>0 && $target && $target[0]['company_id']===$p[0]['company_id']);
                $this->selection['destination']=$target;
                $this->scope.=' · Destino #'.$this->destination.' '.$target[0]['name'];
            }
            $where=' WHERE process_id=?'.($uid>0?' AND user_id=?':'');
            $args=$uid>0?[$id,$uid]:[$id];
            $members=$this->read('SELECT user_id,status FROM test_process_users'.$where.' ORDER BY user_id',$args);
            $this->ensure(!$uid || count($members)===1);
            $this->selection['members']=$members;
            $this->totals['Vínculos de participantes']=count($members);
            if ($uid) $this->scope.=' · Participante #'.$uid;
            $tests=$this->read($ts.$where.' ORDER BY id',$args);
            if ($this->action!=='move') {
                $links=$this->read('SELECT id,user_id,form_id,status FROM test_process_evaluation_assignments'.$where.' ORDER BY id',$args);
                $this->selection['links']=$links;
                $this->totals['Asignaciones de evaluaciones']=count($links);
                $attempts=$this->read($es.$where.' ORDER BY id',$args);
                $known=[];
                foreach ($links as $link) $known[$link['user_id'].':'.$link['form_id']]=true;
                foreach ($attempts as $row) $this->ensure(isset($known[$row['user_id'].':'.$row['activity']]));
            }
            if ($this->action==='process') {
                if ($attempts || $model->processHasResults($id)) {
                    throw new JointRemovalBlocked('El proceso tiene intentos de evaluación o resultados. No se eliminó nada.');
                }
                $this->selection['ranking']=$this->read('SELECT id,source_fingerprint FROM test_ranking_snapshots WHERE process_id=? ORDER BY id',[$id]);
                $this->totals['Instantáneas de clasificación']=count($this->selection['ranking']);
                foreach (['instruments','evaluation_forms','user_fields','profile_admins','user_admins','assignable_profiles'] as $table) {
                    $this->selection[$table]=$this->read("SELECT id FROM test_process_$table WHERE process_id=? ORDER BY id",[$id]);
                    $this->totals['Relaciones de configuración']=($this->totals['Relaciones de configuración']??0)+count($this->selection[$table]);
                }
            }
        }
        if ($this->action==='clear') $this->ensure(count($tests)>0);
        $this->totals['Sesiones de test']=count($tests);
        $this->totals['Intentos de evaluación']=count($attempts);
        foreach ([[$tests,true],[$attempts,false]] as [$list,$test]) {
            foreach ($list as $row) {
                $this->ensure((int)$row['user_id']!==$actor);
                $owner=$this->read("SELECT id,company_id FROM {$core}users WHERE id=?",[$row['user_id']]);
                $this->ensure(count($owner)===1 && ($global || ($company>0 && (int)$owner[0]['company_id']===$company)));
                if (!$global && $row['process_id']) {
                    $this->ensure($model->can($this->actor,(int)$row['process_id'],TestProcessModel::SUPERVISOR_SESSION_PERMISSION)
                        && $model->can($this->actor,(int)$row['process_id'],'view_process_results'));
                }
                $this->detail($row,$test);
            }
        }
        return hash('sha256',json_encode([$this->action,$actor,$company,$id,$uid,$this->destination,
            $this->scope,$this->selection,$this->rows,$this->totals],JSON_THROW_ON_ERROR));
    }

    private function detail(array $row,bool $test): void
    {
        $id=(int)$row['id'];
        $prefix=$test?'test':$this->eval.'evaluation_survey';
        $column=$test?'session_id':'attempt_id';
        $risks=$test?'test_audio_visual_risk_events':$prefix.'_media_risk_events';
        $active='Hay una actividad o un envío en curso o sin confirmar. No se eliminó nada. Espera a que finalice y vuelve a revisar.';
        if (in_array($row['status'],['preparing','in_progress'],true)) throw new JointRemovalBlocked($active);
        $details=[];
        $counts=['Resultados registrados'=>(int)$row['scored']];
        foreach (['answers'=>'Respuestas','activity_events'=>'Eventos de actividad','media_access_audit'=>'Registros de acceso a evidencias']+
                ($test?['answer_scores'=>'Puntajes','reports'=>'Informes']:[]) as $name=>$label) {
            $ids=$this->read("SELECT id FROM {$prefix}_$name WHERE $column=? ORDER BY id",[$id]);
            $details[$name]=array_column($ids,'id');
            $counts[$label]=count($ids);
        }
        if ($test) {
            $details['rollup']=$this->read('SELECT session_id,updated_at FROM test_session_rollups WHERE session_id=?',[$id]);
            $counts['Resúmenes de sesión']=count($details['rollup']);
        }
        $details['keys']=$this->read("SELECT attempt_id,key_version FROM {$prefix}_attempt_media_keys WHERE attempt_id=?",[$id]);
        $counts['Llaves de intento']=count($details['keys']);
        $details['events']=$this->read("SELECT id,evidence_id,event_type FROM $risks WHERE $column=? ORDER BY id",[$id]);
        $counts['Eventos de supervisión']=count($details['events']);
        $waiting=[];
        foreach ($details['events'] as $event) {
            if (in_array($event['event_type'],['media_transfer_pending','media_interruption','media_extension_needed','media_extension_granted'],true)) $waiting[$event['evidence_id']]=true;
            if ($event['event_type']==='media_transfer_received') unset($waiting[$event['evidence_id']]);
        }
        if ($waiting) throw new JointRemovalBlocked($active);
        $media=$this->read("SELECT id,status,processing_status,storage_key,sha256,file_size,uploaded_bytes FROM {$prefix}_media_evidence WHERE $column=? ORDER BY id",[$id]);
        $captures=$this->read("SELECT id,storage_key,sha256,file_size FROM {$prefix}_screen_captures WHERE $column=? ORDER BY id",[$id]);
        $counts+=['Videos o segmentos'=>0,'Capturas'=>count($captures),'Fragmentos'=>0,'Trabajos de procesamiento'=>0];
        $files=[];
        foreach ($media as $m) {
            if (!in_array($m['status'],['saved','not_supported','not_consented'],true)
                || in_array($m['processing_status'],['queued','processing','failed'],true)) throw new JointRemovalBlocked($active);
            $chunks=$this->read("SELECT id,chunk_number,storage_key,size_bytes,sha256 FROM {$prefix}_media_chunks WHERE evidence_id=? ORDER BY id",[$m['id']]);
            $jobs=$this->read("SELECT id,status FROM {$prefix}_media_processing_jobs WHERE evidence_id=? ORDER BY id",[$m['id']]);
            foreach ($jobs as $job) if ($job['status']!=='completed') throw new JointRemovalBlocked($active);
            $details['segments'][]=[$m,$chunks,$jobs];
            $counts['Fragmentos']+=count($chunks);
            $counts['Trabajos de procesamiento']+=count($jobs);
            if ($m['status']==='saved') {
                $this->ensure(!empty($m['storage_key']));
                $counts['Videos o segmentos']++;
                $files[$m['storage_key']]=(int)$m['file_size'];
            } else $this->ensure(!$chunks && empty($m['storage_key']));
        }
        if ($media||$captures||$details['keys']||$counts['Respuestas']||$counts['Resultados registrados']) $this->ensure(has_result_access() && ($test||has_permission('manage_evaluation_surveys')));
        if ($details['keys'] && !$media) throw new JointRemovalBlocked($active);
        foreach ($captures as $capture) $files[$capture['storage_key']]=(int)$capture['file_size'];
        $base=BASE_PATH.'/storage/'.($test?'test':'evaluation').'-evidence/';
        $path=($test?'sessions/':'attempts/').$id;
        $directory=$base.$path;
        $pending=dirname($directory).'/.reset-'.$id.'.pending';
        $this->ensure(!file_exists($pending) && !is_link($pending) && !is_link($directory));
        $physical=[];
        if (is_dir($directory)) {
            $this->ensure(realpath($directory)===$directory);
            $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
            foreach ($entries as $file) {
                $this->ensure(!$file->isLink());
                if ($file->isDir()) continue;
                $key=substr($file->getPathname(),strlen($base));
                $this->ensure($file->isFile() && isset($files[$key]) && $files[$key]>0 && $files[$key]===$file->getSize());
                $physical[$key]=[$file->getSize(),$file->getMTime(),$file->getInode()];
            }
        }
        $this->ensure(count($files)===count($physical));
        ksort($physical);
        $details['storage']=[$captures,$physical];
        $counts['Archivos físicos']=count($physical);
        $counts['Bytes en disco']=array_sum($files);
        $this->selection['attempts'][]=[$row,$details];
        foreach ($counts as $key=>$count) $this->totals[$key]=($this->totals[$key]??0)+$count;
        $this->rows[]=['id'=>$id,'test'=>$test,'process'=>(int)$row['process_id'],'activity'=>(int)$row['activity'],
            'user'=>(int)$row['user_id'],'counts'=>$counts];
    }

    private function apply(?Closure $original): void
    {
        if ($original) {
            if (!$original()) throw new JointRemovalBlocked('La operación ya no cumple las condiciones. No se eliminó nada.');
        } else {
            $this->ensure(in_array($this->action,['participant','participants','form','company','cleanup'],true));
            foreach ($this->rows as $row) {
                $table=$row['test']?'test_sessions':$this->eval.'evaluation_survey_attempts';
                $this->ensure($this->db->execute("DELETE FROM $table WHERE id=? AND user_id=?",[$row['id'],$row['user']])===1);
            }
            if ($this->companyRemoval) {
                $this->companyRemoval->finish();
            } elseif ($this->action==='form') {
                $this->ensure($this->db->execute("DELETE FROM {$this->eval}evaluation_survey_forms WHERE id=?",[$this->id])===1);
            } else {
                $where=' WHERE process_id=?'.($this->user?' AND user_id=?':'');
                $args=$this->user?[$this->id,$this->user]:[$this->id];
                $this->ensure($this->db->execute('DELETE FROM test_process_evaluation_assignments'.$where,$args)===count($this->selection['links']));
                $this->ensure($this->db->execute('DELETE FROM test_process_users'.$where,$args)===count($this->selection['members']));
            }
        }
        foreach ($this->rows as $row) {
            $table=$row['test']?'test_sessions':$this->eval.'evaluation_survey_attempts';
            $this->ensure(!$this->db->fetch("SELECT id FROM $table WHERE id=?",[$row['id']]));
        }
    }

}
