<?php
declare(strict_types=1);

/** Una sola conexión y una única selección para vista previa, bloqueo y baja. */
final class CompanyDeletionService
{
    private array $files = [];
    private array $snapshot = [];
    private array $counts = [];
    private array $deletes = [];
    private string $core;
    private string $ev;
    private string $iv;

    public function __construct(private Database $db, private int $id, private bool $cleanup, private bool $lock)
    {
        $this->core = database_identifier('core').'.';
        $this->ev = database_identifier('evaluaciones_encuestas').'.';
        $this->iv = database_identifier('interviews').'.';
    }

    // No se reciben rutas desde el formulario. Los productores tienen raíces separadas.
    private function attachment(string $relative, ?int $size=null, ?string $sha=null): void
    {
        $this->check(!isset($this->files[$relative]));
        $stat=AttemptResetStorage::attachmentInfo($relative);
        $this->check(($size===null || $stat['size']===$size) && ($sha===null || hash_equals($stat['sha'],$sha)));
        $this->files[$relative]=$stat;
    }

    /** Una lectura por conjunto de claves. Cualquier segunda referencia impide la baja. */
    private function exclusive(array $tables,string $column,array $keys): void
    {
        if (!$keys) return;
        $refs=[];
        foreach ($tables as $table) {
            $where=$this->filter($column,$keys);
            foreach ($this->db->fetchAll("SELECT $column AS k FROM $table WHERE $where ORDER BY $column".($this->lock?' FOR UPDATE':''),$keys) as $row) {
                $this->check(!isset($refs[$row['k']]));
                $refs[$row['k']]=true;
            }
        }
        $this->check(count($refs)===count($keys) && !array_diff($keys,array_keys($refs)));
    }

    private function questionFiles(array $questions): void
    {
        $where=$this->filter('question_id',$this->ids($questions));
        $table=$this->ev.'evaluation_survey_question_media';
        $rows=$this->collect('Archivos de preguntas',$table,$where,$this->ids($questions),'id,question_id,storage_key,file_size,sha256');
        $forms=array_column($questions,'form_id','id');
        $this->exclusive([$table],'storage_key',array_column($rows,'storage_key'));
        foreach ($rows as $r) {
            $qid=(int)$r['question_id'];
            $expected='form_'.(int)$forms[$qid].'/question_'.$qid.'_'.$r['sha256'].'.';
            $this->check(str_starts_with($r['storage_key'],$expected));
            $this->attachment('storage/evaluation-question-media/'.$r['storage_key'],(int)$r['file_size'],$r['sha256']);
        }
    }

    private function interviewFiles(array $docs,array $appointments,array $jobs,array $users): void
    {
        $this->check(!$this->cleanup || !$docs);
        $links=array_column($appointments,null,'id');
        $this->exclusive([$this->iv.'interview_documents'],'storage_path',array_column($docs,'storage_path'));
        foreach ($docs as $doc) {
            $appointment=$doc['appointment_id']===null ? null : ($links[(int)$doc['appointment_id']]??null);
            $process=(int)($doc['process_id']??$appointment['process_id']??0);
            $uid=(int)($doc['candidate_user_id']??$appointment['candidate_user_id']??0);
            $this->check(in_array($process,$jobs,true) && (!$uid||in_array($uid,$users,true))
                && (!$doc['appointment_id'] || ($appointment && (int)$appointment['process_id']===$process && (int)$appointment['candidate_user_id']===$uid))
                && $doc['processing_status']!=='pending' && basename($doc['storage_path'])===$doc['stored_name']
                && str_starts_with($doc['storage_path'],'storage/interviews/'));
            $this->attachment($doc['storage_path'],(int)$doc['file_size'],$doc['sha256']);
        }
    }

    private function reportFiles(array $batches,array $items,array $logs,array $processes): void
    {
        $pdf=[]; $keys=[]; $zipCount=0;
        $executions=array_column($logs,'user_id','id');
        foreach ($items as $item) {
            $id=(int)$item['batch_id'];
            $uid=(int)$item['user_id'];
            $this->check(!$item['execution_id'] || (int)($executions[$item['execution_id']]??0)===$uid);
            $key=$item['storage_key'];
            if (!$key) {
                $this->check($item['status']==='failed' && !$item['file_size']);
                continue;
            }
            $this->check($item['status']==='completed' && str_starts_with($key,"report_batches/$id/pdf/")
                && str_ends_with($key,'_'.$uid.'.pdf'));
            $this->attachment('tmp/'.$key,(int)$item['file_size']);
            $pdf[$id][basename($key)]=$this->files['tmp/'.$key];
            $keys[]=$key;
        }
        $this->counts['Informes PDF de lotes']=count($keys);
        foreach ($batches as $batch) {
            $id=(int)$batch['id'];
            $this->check(!$batch['process_id']||in_array((int)$batch['process_id'],$processes,true));
            $key=$batch['storage_key'];
            if (!$key) {
                $this->check($batch['status']!=='completed');
                continue;
            }
            $this->check($batch['status']==='completed' && $key==="report_batches/$id/reportes_$id.zip"
                && count($pdf[$id]??[])===(int)$batch['total_items'] && !empty($pdf[$id]));
            $this->attachment('tmp/'.$key);
            $keys[]=$key;
            $zip=new ZipArchive();
            $this->check($zip->open(BASE_PATH.'/tmp/'.$key,ZipArchive::RDONLY)===true);
            try {
                $expected=$pdf[$id];
                $this->check($zip->numFiles===count($expected));
                for ($n=0;$n<$zip->numFiles;$n++) {
                    $entry=$zip->statIndex($n);
                    $name=$entry['name']??'';
                    $this->check(isset($expected[$name]) && $entry['size']===$expected[$name]['size']);
                    $stream=$zip->getStream($name);
                    $this->check(is_resource($stream));
                    try {
                        $hash=hash_init('sha256');
                        $this->check(hash_update_stream($hash,$stream)===$entry['size']
                            && hash_equals($expected[$name]['sha'],hash_final($hash)));
                    } finally {
                        fclose($stream);
                    }
                    unset($expected[$name]);
                }
                $this->check(!$expected);
            } finally {
                $zip->close();
            }
            $zipCount++;
        }
        $this->exclusive([$this->core.'report_generation_batches',$this->core.'report_generation_batch_items'],'storage_key',$keys);
        $this->counts['Archivos ZIP de lotes']=$zipCount;
    }

    private function check(bool $ok): void
    {
        if (!$ok) throw new JointRemovalBlocked('No se eliminó nada. Hay vínculos externos, operaciones pendientes o archivos que requieren conciliación.');
    }

    // Solo recibe tablas, columnas y condiciones definidas por esta clase.
    private function collect(string $label, string $table, string $where, array $args,
        string $fields='id', bool $delete=false): array
    {
        $rows=$this->db->fetchAll("SELECT $fields FROM $table WHERE $where ORDER BY 1".($this->lock?' FOR UPDATE':''),$args);
        $this->snapshot[$table]=$rows;
        $this->counts[$label]=count($rows);
        if ($delete && $rows) $this->deletes[]=[$table,$where,$args,count($rows)];
        return $rows;
    }

    private function ids(array $rows): array
    {
        return array_map('intval',array_column($rows,'id'));
    }

    private function filter(string $column, array $ids): string
    {
        return $ids ? $column.' IN ('.implode(',',array_fill(0,count($ids),'?')).')' : '0=1';
    }

    public function inventory(string $tests, string $attempts): array
    {
        $c=$this->core; $v=$this->ev; $i=$this->iv; $company=[$this->id];
        $this->check($this->id>0 && $this->db->pdo()->inTransaction()===$this->lock);
        $schemas=[database_name('tests'),database_name('core'),database_name('evaluaciones_encuestas'),database_name('interviews')];
        $engines=$this->db->fetchAll("SELECT table_schema AS dbname,engine FROM information_schema.tables
            WHERE table_schema IN (?,?,?,?) AND table_type='BASE TABLE' GROUP BY table_schema,engine",$schemas);
        $this->check(count($engines)===4 && count(array_unique(array_column($engines,'dbname')))===4);
        foreach ($engines as $engine) $this->check(strtolower((string)$engine['engine'])==='innodb');
        $isolation=$this->db->fetch("SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation','tx_isolation')");
        $this->check(in_array($isolation['Value']??'',['REPEATABLE-READ','SERIALIZABLE'],true));
        $co=$this->collect('Empresas seleccionadas',$c.'companies','id=?',$company,'id,name,url_prefix',!$this->cleanup);
        $this->check(count($co)===1);
        if ($this->cleanup) {
            $prefix=trim((string)$co[0]['url_prefix']);
            if ($prefix==='' || !hash_equals($prefix,trim((string)($_POST['confirmation_prefix']??'')))) {
                throw new JointRemovalBlocked('El prefijo de confirmación no coincide. No se eliminó nada.');
            }
            unset($this->counts['Empresas seleccionadas']);
        }
        $users=$this->ids($this->collect('Cuentas',$c.'users',"company_id=?".($this->cleanup?" AND role='usuario'":''),$company,'id,role,is_active',true));
        $actor=current_user();
        $this->check($actor && ($actor['role']??'')==='admin' && (int)($actor['company_id']??0)===0
            && has_permission('manage_companies') && (int)$actor['id']>0);
        $this->check(!in_array((int)$actor['id'],$users,true) && (!$this->cleanup||$users));
        $u=$this->filter('user_id',$users);
        // Evitar cambios indirectos de autoría por FK SET NULL en informes ajenos.
        if ($users) {
            foreach ([
                'report_definitions'=>['created_by','updated_by','approved_by'],
                'report_definition_versions'=>['created_by'],
                'report_functionality_assignments'=>['assigned_by'],
                'report_generation_batches'=>['requested_by'],
                'report_company_assignments'=>['assigned_by'],
                'report_execution_logs'=>['executed_by'],
            ] as $table=>$columns) {
                $local=in_array($table,['report_generation_batches','report_company_assignments','report_execution_logs'],true);
                foreach ($columns as $column) {
                    $where=$this->filter($column,$users);
                    $outside=$local && !$this->cleanup;
                    if ($outside) $where.=' AND (company_id IS NULL OR company_id<>?)';
                    $this->check(!$this->db->fetch("SELECT 1 FROM $c$table WHERE $where LIMIT 1".($this->lock?' FOR UPDATE':''),
                        $outside?array_merge($users,$company):$users));
                }
            }
        }
        $processes=$this->ids($this->collect('Procesos de test','test_processes','company_id=?',$company,'id,status',!$this->cleanup));
        $forms=$this->ids($this->collect('Formularios',$v.'evaluation_survey_forms','company_id=?',$company,'id,status',!$this->cleanup));
        $proc=$this->filter('process_id',$processes);
        $form=$this->filter('form_id',$forms);
        $where=$this->cleanup?$u:"($u OR $proc)";
        $args=$this->cleanup?$users:array_merge($users,$processes);
        $sessions=$this->db->fetchAll("$tests WHERE $where ORDER BY id".($this->lock?' FOR UPDATE':''),$args);
        $evalWhere=$this->cleanup?$u:"($where OR $form)";
        $evalArgs=$this->cleanup?$users:array_merge($args,$forms);
        $evaluations=$this->db->fetchAll("$attempts WHERE $evalWhere ORDER BY id".($this->lock?' FOR UPDATE':''),$evalArgs);
        foreach ([$sessions,$evaluations] as $n=>$rows) foreach ($rows as $row) {
            $this->check(in_array((int)$row['user_id'],$users,true)
                && (!$row['process_id'] || in_array((int)$row['process_id'],$processes,true))
                && (!$n || in_array((int)$row['activity'],$forms,true)));
        }
        foreach (['test_process_users'=>'Participaciones','test_process_evaluation_assignments'=>'Asignaciones de evaluaciones',
            'test_process_user_admins'=>'Administradores de procesos'] as $table=>$label) {
            $withForm=$table==='test_process_evaluation_assignments';
            $links=$this->collect($label,$table,$withForm?$evalWhere:$where,$withForm?$evalArgs:$args,
                'id,process_id,user_id'.($withForm?',form_id':''),$this->cleanup);
            foreach ($links as $link) $this->check(in_array((int)$link['process_id'],$processes,true)
                && in_array((int)$link['user_id'],$users,true) && (!$withForm||in_array((int)$link['form_id'],$forms,true)));
        }
        if (!$this->cleanup) {
            $links=$this->collect('Vínculos de formularios','test_process_evaluation_forms',"$proc OR $form",array_merge($processes,$forms),'id,process_id,form_id');
            foreach ($links as $link) $this->check(in_array((int)$link['process_id'],$processes,true)&&in_array((int)$link['form_id'],$forms,true));
            foreach (['instruments'=>'Instrumentos asignados','profile_admins'=>'Perfiles de gestión','assignable_profiles'=>'Perfiles asignables','user_fields'=>'Campos de proceso'] as $table=>$label) {
                $this->collect($label,'test_process_'.$table,$proc,$processes);
            }
            $this->collect('Instantáneas de clasificación','test_ranking_snapshots',$proc,$processes);
            $this->collect('Instrumentos de empresa','company_test_instruments','company_id=?',$company,'id',true);
            $this->collect('Clasificaciones de empresa','test_ranking_company_assignments','company_id=?',$company,'preset_id',true);
            $questions=$this->collect('Preguntas',$v.'evaluation_survey_questions',$form,$forms,'id,form_id');
            $q=$this->filter('question_id',$this->ids($questions));
            $this->collect('Opciones de respuesta',$v.'evaluation_survey_question_options',$q,$this->ids($questions));
            $this->questionFiles($questions);
            $this->collect('Configuración de marca',$c.'company_branding','company_id=?',$company);
            $this->collect('Configuración de correo',$c.'company_mail_settings','company_id=?',$company);
            $this->collect('Informes asignados',$c.'report_company_assignments','company_id=?',$company);
            $fields=$this->ids($this->collect('Campos de empresa',$c.'user_field_definitions','company_id=?',$company));
            $this->snapshot['branding']=AttemptResetStorage::brandingInventory($this->id);
            $this->counts['Archivos de marca']=count($this->snapshot['branding']);
        } else {
            unset($this->counts['Procesos de test'],$this->counts['Formularios']);
            $fields=[];
        }
        $values=$this->collect('Valores personalizados',$c.'user_field_values',$u.' OR '.$this->filter('field_id',$fields),array_merge($users,$fields),'id,user_id');
        foreach ($values as $row) $this->check(in_array((int)$row['user_id'],$users,true));
        foreach (['login_verification_codes'=>'Códigos de acceso','password_reset_tokens'=>'Restablecimientos de contraseña',
            'user_login_events'=>'Eventos de ingreso','user_verification_checks'=>'Verificaciones de acceso',
            'component_validation_events'=>'Eventos de componentes'] as $table=>$label) {
            $both=!$this->cleanup && in_array($table,['component_validation_events','user_verification_checks'],true);
            $rows=$this->collect($label,$c.$table,$both?"company_id=? OR $u":$u,$both?array_merge($company,$users):$users,$both?'id,user_id,company_id':'id');
            if ($both) foreach ($rows as $r) $this->check((!$r['company_id']||(int)$r['company_id']===$this->id)
                && (!$r['user_id']||in_array((int)$r['user_id'],$users,true)));
        }
        $batches=$this->collect('Lotes de informes',$c.'report_generation_batches','company_id=?',$company,'id,status,storage_key,process_id,total_items',!$this->cleanup);
        $batch=$this->ids($batches);
        if ($this->cleanup) unset($this->counts['Lotes de informes']);
        else foreach ($batches as $r) $this->check(in_array($r['status'],['completed','failed','cancelled'],true));
        $logs=$this->collect('Ejecuciones de informes',$c.'report_execution_logs',$this->cleanup?$u:"company_id=? OR $u",
            $this->cleanup?$users:array_merge($company,$users),'id,company_id,user_id,status',true);
        foreach ($logs as $r) $this->check((int)$r['company_id']===$this->id && $r['status']!=='started' && (!$r['user_id']||in_array((int)$r['user_id'],$users,true)));
        $items=$this->collect('Elementos de lotes',$c.'report_generation_batch_items',$this->cleanup?$u:$u.' OR '.$this->filter('batch_id',$batch),
            $this->cleanup?$users:array_merge($users,$batch),'id,batch_id,user_id,status,storage_key,file_size,execution_id',true);
        foreach ($items as $r) $this->check(!$this->cleanup && in_array((int)$r['batch_id'],$batch,true)
            && in_array((int)$r['user_id'],$users,true) && in_array($r['status'],['completed','failed'],true));
        if (!$this->cleanup) $this->reportFiles($batches,$items,$logs,$processes);
        $jobs=$this->collect('Procesos de entrevista',$i.'interview_processes','company_id=?',$company,'id,status',!$this->cleanup);
        $jobIds=$this->ids($jobs);
        if ($this->cleanup) unset($this->counts['Procesos de entrevista']);
        else {
            foreach ($jobs as $r) $this->check($r['status']!=='in_progress');
            $this->collect('Perfiles de entrevista',$i.'interview_job_profiles',$this->filter('process_id',$jobIds),$jobIds);
        }
        $candidate=$this->filter('candidate_user_id',$users);
        $job=$this->filter('process_id',$jobIds);
        $appointments=$this->collect('Citas de entrevista',$i.'interview_appointments',$this->cleanup?$candidate:"$candidate OR $job",
            $this->cleanup?$users:array_merge($users,$jobIds),'id,process_id,candidate_user_id,meeting_status,transcript_status,final_report_status,moderator_brief_status',$this->cleanup);
        foreach ($appointments as $r) $this->check(in_array((int)$r['process_id'],$jobIds,true)&&in_array((int)$r['candidate_user_id'],$users,true)
            && in_array($r['meeting_status'],['finished','cancelled'],true) && !in_array($r['transcript_status'],['recording','processing'],true)
            && !in_array($r['final_report_status'],['pending','processing'],true) && $r['moderator_brief_status']!=='processing');
        $ids=$this->ids($appointments);
        $appt=$this->filter('appointment_id',$ids);
        $docs=$this->collect('Documentos de entrevista',$i.'interview_documents',"$appt OR $candidate".($this->cleanup?'':" OR $job"),
            array_merge($ids,$users,$this->cleanup?[]:$jobIds),
            'id,process_id,appointment_id,candidate_user_id,stored_name,storage_path,file_size,sha256,processing_status',!$this->cleanup);
        $this->interviewFiles($docs,$appointments,$jobIds,$users);
        if (!$this->cleanup) {
            $this->counts['Archivos adicionales de la empresa']=count($this->files);
            $this->counts['Bytes adicionales']=array_sum(array_column($this->files,'size'));
            $this->snapshot['attachments']=$this->files;
        }
        foreach (['evaluations'=>'Evaluaciones de entrevista','notes'=>'Notas de entrevista','transcription_events'=>'Eventos de transcripción',
            'report_jobs'=>'Tareas de informes'] as $table=>$label) {
            $tasks=$this->collect($label,$i.'interview_'.$table,$appt,$ids,$table==='report_jobs'?'id,status':'id');
            if ($table==='report_jobs') foreach ($tasks as $r) $this->check(!in_array($r['status'],['pending','processing'],true));
        }
        $this->snapshot['deletes']=$this->deletes;
        return [$co[0]['name'],$this->counts,$this->snapshot,$sessions,$evaluations];
    }

    /** Se ejecuta después de retirar los intentos, dentro de la misma transacción. */
    public function finish(): void
    {
        $this->check($this->lock && $this->db->pdo()->inTransaction());
        foreach (array_reverse($this->deletes) as [$table,$where,$params,$expected]) {
            $this->check($this->db->execute("DELETE FROM $table WHERE $where",$params)===$expected);
        }
    }
}
