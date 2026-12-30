<?php
$userResult = $userResult ?? [];
$results = $results ?? [];
$evaluationResults = $evaluationResults ?? [];
$progressActivities = $progressActivities ?? [];
$process = $process ?? null;
$canReopenActivities = $canReopenActivities ?? false;
$allowActivityReopen = (int) ($process['allow_expired_reopen'] ?? 0) === 1 && !empty($canReopenActivities);
$sessionStatusLabels = [
    'assigned' => 'Asignada',
    'in_progress' => 'En curso',
    'completed' => 'Completada',
    'cancelled' => 'Cancelada',
    'expired' => 'Expirada',
];

if (!function_exists('test_result_supports_correct_answers')) {
    function test_result_supports_correct_answers(array $result): bool
    {
        return !empty(($result['resultContext'] ?? [])['supports_correct_answers']);
    }
}

if (!function_exists('test_user_results_uses_scale_columns')) {
    function test_user_results_uses_scale_columns(array $session): bool
    {
        return in_array((string) ($session['instrument_code'] ?? ''), ['ticl_barratt', 'ipip_16pf', 'riasec'], true);
    }
}

if (!function_exists('test_user_results_scale_value')) {
    function test_user_results_scale_value(array $session, array $row): string
    {
        $fields = (string) ($session['instrument_code'] ?? '') === 'ticl_barratt'
            ? ['raw_score', 'score', 'adjusted_score', 'transformed_score']
            : ['transformed_score', 'adjusted_score', 'raw_score', 'score'];

        foreach ($fields as $field) {
            if (!array_key_exists($field, $row) || $row[$field] === null || $row[$field] === '') {
                continue;
            }

            return is_numeric($row[$field])
                ? (string) round((float) $row[$field], 2)
                : (string) $row[$field];
        }

        return '-';
    }
}

if (!function_exists('test_user_results_option_pairs')) {
    function test_user_results_option_pairs(?string $options): array
    {
        $pairs = [];
        foreach (explode(';', (string) $options) as $option) {
            [$value, $label] = array_pad(array_map('trim', explode('=', $option, 2)), 2, null);
            if ($value !== null && $value !== '') {
                $pairs[$value] = $label ?: $value;
            }
        }

        return $pairs;
    }
}

if (!function_exists('test_user_results_choice_marker')) {
    function test_user_results_choice_marker(int $index): string
    {
        $marker = '';
        $index++;

        while ($index > 0) {
            $index--;
            $marker = chr(65 + ($index % 26)) . $marker;
            $index = intdiv($index, 26);
        }

        return $marker;
    }
}

if (!function_exists('test_user_results_selected_values')) {
    function test_user_results_selected_values(array $item): array
    {
        $answer = trim((string) ($item['answer_value'] ?? ''));
        if ($answer === '') {
            return [];
        }

        if (($item['item_type'] ?? '') === 'multiple_choice') {
            $decodedAnswer = json_decode($answer, true);
            if (is_array($decodedAnswer)) {
                return array_values(array_filter(array_map('strval', $decodedAnswer), static fn(string $value): bool => trim($value) !== ''));
            }

            return array_values(array_filter(array_map('trim', explode(',', $answer)), static fn(string $value): bool => $value !== ''));
        }

        return [$answer];
    }
}

if (!function_exists('test_user_results_normalize_choice_value')) {
    function test_user_results_normalize_choice_value(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) (preg_replace('/\s+/u', ' ', $value) ?? $value));
    }
}

if (!function_exists('test_user_results_evaluation_selected_values')) {
    function test_user_results_evaluation_selected_values(string $answer, string $questionType, array $options): array
    {
        $answer = trim($answer);
        if ($answer === '') {
            return [];
        }

        if ($questionType === 'multiple_choice') {
            $normalizedAnswer = test_user_results_normalize_choice_value($answer);
            foreach ($options as $option) {
                $value = (string) ($option['option_value'] ?? '');
                $label = (string) ($option['option_label'] ?? $value);
                if ($normalizedAnswer === test_user_results_normalize_choice_value($value)
                    || $normalizedAnswer === test_user_results_normalize_choice_value($label)) {
                    return [$answer];
                }
            }

            $decodedAnswer = json_decode($answer, true);
            if (is_array($decodedAnswer)) {
                return array_values(array_filter(array_map('strval', $decodedAnswer), static fn(string $value): bool => trim($value) !== ''));
            }

            return array_values(array_filter(array_map('trim', explode(',', $answer)), static fn(string $value): bool => $value !== ''));
        }

        return [$answer];
    }
}

if (!function_exists('test_user_results_prompt_html')) {
    function test_user_results_prompt_html(string $prompt, ?string $legacyImageUrl = null): string
    {
        $htmlPrefix = '__html64__:';
        $blocksPrefix = '__blocks64__:';
        $html = '';

        if (strpos($prompt, $htmlPrefix) === 0) {
            $payload = substr($prompt, strlen($htmlPrefix));
            $decoded = base64_decode($payload, true);
            $html = $decoded !== false ? $decoded : '';
        } elseif (strpos($prompt, $blocksPrefix) === 0) {
            $payload = substr($prompt, strlen($blocksPrefix));
            $decoded = base64_decode($payload, true);
            $blocks = $decoded !== false ? json_decode($decoded, true) : null;
            if (is_array($blocks)) {
                foreach ($blocks as $block) {
                    if (($block['type'] ?? '') === 'image' && !empty($block['url'])) {
                        $html .= '<p><img src="' . e((string) $block['url']) . '" alt=""></p>';
                    } elseif (($block['type'] ?? '') === 'text' && trim((string) ($block['text'] ?? '')) !== '') {
                        $html .= '<p>' . nl2br(e((string) $block['text'])) . '</p>';
                    }
                }
            }
        } elseif (trim($prompt) !== '') {
            if (preg_match('/<(p|br|img|strong|b|em|i|u|ul|ol|li)\b/i', $prompt)) {
                $html = html_entity_decode($prompt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } else {
                $html = '<p>' . nl2br(e($prompt)) . '</p>';
            }
        }

        if ($legacyImageUrl) {
            $html .= '<p><img src="' . e($legacyImageUrl) . '" alt=""></p>';
        }

        return test_user_results_sanitize_prompt_html($html);
    }
}

if (!function_exists('test_user_results_sanitize_prompt_html')) {
    function test_user_results_sanitize_prompt_html(string $html): string
    {
        $clean = strip_tags($html, '<p><br><img><strong><b><em><i><u><ul><ol><li>');
        $clean = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? '';
        $clean = preg_replace('/\s+(class|id|srcset|sizes|title|loading)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? '';
        $clean = preg_replace_callback('/<(p|li)\b([^>]*)>/i', static function (array $match): string {
            $tag = strtolower($match[1]);
            $attrs = $match[2] ?? '';
            $safeStyles = [];

            if (preg_match('/\sstyle\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', $attrs, $styleMatch)) {
                $style = trim($styleMatch[1], '"\'');
                if (preg_match('/(?:^|;)\s*text-align\s*:\s*(left|center|right|justify)/i', $style, $alignMatch)) {
                    $safeStyles[] = 'text-align: ' . strtolower($alignMatch[1]);
                }
                if (preg_match('/(?:^|;)\s*margin-left\s*:\s*([0-9]+)px/i', $style, $marginMatch)) {
                    $marginLeft = min((int) $marginMatch[1], 240);
                    if ($marginLeft > 0) {
                        $safeStyles[] = 'margin-left: ' . $marginLeft . 'px';
                    }
                }
            }

            return '<' . $tag . ($safeStyles ? ' style="' . e(implode('; ', $safeStyles)) . '"' : '') . '>';
        }, $clean) ?? '';
        $clean = preg_replace('/<(strong|b|em|i|u|ul|ol|br)\b[^>]*>/i', '<$1>', $clean) ?? '';
        $clean = preg_replace_callback('/<img\b[^>]*>/i', static function (array $match): string {
            $tag = $match[0];
            if (!preg_match('/\ssrc\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', $tag, $srcMatch)) {
                return '';
            }

            $src = trim($srcMatch[1], '"\'');
            if (!preg_match('/^(https?:\/\/|\/|data:image\/)/i', $src)) {
                return '';
            }

            return '<img src="' . e($src) . '" alt="">';
        }, $clean) ?? '';

        return $clean;
    }
}

if (!function_exists('test_user_results_answer_detail_html')) {
    function test_user_results_answer_detail_html(array $items): void
    {
        if (!$items) {
            echo '<div class="alert alert-light border mb-0" data-inline-alert>No hay preguntas directas asociadas a este resultado. Puede tratarse de una escala derivada o calculada desde otras escalas.</div>';
            return;
        }
        ?>
        <div class="answered-review-list mt-3">
            <?php foreach ($items as $index => $item): ?>
                <?php
                $options = test_user_results_option_pairs($item['options'] ?? '');
                $selectedValues = test_user_results_selected_values($item);
                $itemType = (string) ($item['item_type'] ?? '');
                if ($itemType === 'multiple_choice' && count($selectedValues) > 1) {
                    $normalizedAnswer = test_user_results_normalize_choice_value((string) ($item['answer_value'] ?? ''));
                    foreach ($options as $value => $label) {
                        if ($normalizedAnswer === test_user_results_normalize_choice_value((string) $value)
                            || $normalizedAnswer === test_user_results_normalize_choice_value((string) $label)) {
                            $selectedValues = [(string) ($item['answer_value'] ?? '')];
                            break;
                        }
                    }
                }
                $selectedSet = array_fill_keys(array_map('test_user_results_normalize_choice_value', $selectedValues), true);
                ?>
                <article class="test-question-card">
                    <div class="test-question-head">
                        <span class="test-question-number"><?= str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) ?></span>
                        <div>
                            <?php if (!empty($item['scale_name'])): ?>
                                <div class="test-question-scale"><?= e((string) $item['scale_name']) ?></div>
                            <?php endif; ?>
                            <div class="test-question-content">
                                <?= test_user_results_prompt_html((string) ($item['prompt'] ?? ''), $item['image_url'] ?? null) ?>
                            </div>
                        </div>
                    </div>

                    <?php if (in_array($itemType, ['likert', 'single_choice', 'multiple_choice'], true) && $options): ?>
                        <div class="test-choice-grid">
                            <?php $choiceIndex = 0; ?>
                            <?php $hasVisibleSelection = false; ?>
                            <?php foreach ($options as $value => $label): ?>
                                <?php
                                $isSelected = isset($selectedSet[test_user_results_normalize_choice_value((string) $value)])
                                    || isset($selectedSet[test_user_results_normalize_choice_value((string) $label)]);
                                $hasVisibleSelection = $hasVisibleSelection || $isSelected;
                                ?>
                                <label class="test-choice-card <?= $isSelected ? 'is-selected' : '' ?>">
                                    <input type="<?= $itemType === 'multiple_choice' ? 'checkbox' : 'radio' ?>" disabled <?= $isSelected ? 'checked' : '' ?>>
                                    <span class="test-choice-mark"><?= e(test_user_results_choice_marker($choiceIndex++)) ?></span>
                                    <span><?= e((string) $label) ?></span>
                                </label>
                            <?php endforeach; ?>
                            <?php if (!$selectedValues): ?>
                                <div class="answered-free-response">
                                    <span class="text-muted small">Respuesta</span>
                                    <strong>Sin respuesta</strong>
                                </div>
                            <?php elseif (!$hasVisibleSelection): ?>
                                <div class="answered-free-response">
                                    <span class="text-muted small">Respuesta registrada</span>
                                    <strong><?= e(implode(', ', $selectedValues)) ?></strong>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="answered-free-response">
                            <span class="text-muted small">Respuesta</span>
                            <strong><?= $selectedValues ? e(implode(', ', $selectedValues)) : 'Sin respuesta' ?></strong>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <?php
    }
}

if (!function_exists('test_user_results_evaluation_answer_detail_html')) {
    function test_user_results_evaluation_answer_detail_html(array $questions, array $answers): void
    {
        if (!$questions) {
            echo '<div class="alert alert-light border mb-0" data-inline-alert>No hay preguntas o respuestas asociadas a esta evaluación.</div>';
            return;
        }
        ?>
        <div class="answered-review-list mt-3">
            <?php foreach ($questions as $index => $question): ?>
                <?php
                $questionId = (int) ($question['id'] ?? 0);
                $answer = (string) ($answers[$questionId]['answer_value'] ?? $question['answer_value'] ?? '');
                $questionType = (string) ($question['question_type'] ?? '');
                $options = [];
                foreach (($question['options'] ?? []) as $option) {
                    $options[(string) ($option['option_value'] ?? '')] = (string) ($option['option_label'] ?? $option['option_value'] ?? '');
                }
                $optionRows = [];
                foreach ($options as $value => $label) {
                    $optionRows[] = ['option_value' => $value, 'option_label' => $label];
                }
                $selectedValues = test_user_results_evaluation_selected_values($answer, $questionType, $optionRows);
                $selectedSet = array_fill_keys(array_map('test_user_results_normalize_choice_value', $selectedValues), true);
                ?>
                <article class="test-question-card">
                    <div class="test-question-head">
                        <span class="test-question-number"><?= str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) ?></span>
                        <div class="test-question-content">
                            <?= test_user_results_prompt_html((string) ($question['question_text'] ?? 'Pregunta')) ?>
                        </div>
                    </div>
                    <?php if ($questionType === 'matrix'): ?>
                        <?php $matrix = json_decode($answer, true); $matrix = is_array($matrix) ? array_map('strval', $matrix) : []; ?>
                        <div class="test-choice-grid">
                            <?php foreach (($question['options'] ?? []) as $option): ?>
                                <?php $key = (string) ($option['option_value'] ?? ''); $value = (string) ($matrix[$key] ?? ''); ?>
                                <div class="test-choice-card <?= $value !== '' ? 'is-selected' : '' ?>">
                                    <span><?= e((string) ($option['option_label'] ?? $key)) ?></span>
                                    <strong><?= e($value !== '' ? $value : 'Sin respuesta') ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php elseif ($options): ?>
                        <div class="test-choice-grid">
                            <?php $choiceIndex = 0; $hasVisibleSelection = false; ?>
                            <?php foreach ($options as $value => $label): ?>
                                <?php $isSelected = isset($selectedSet[test_user_results_normalize_choice_value((string) $value)]) || isset($selectedSet[test_user_results_normalize_choice_value((string) $label)]); $hasVisibleSelection = $hasVisibleSelection || $isSelected; ?>
                                <label class="test-choice-card <?= $isSelected ? 'is-selected' : '' ?>">
                                    <input type="<?= $questionType === 'multiple_choice' ? 'checkbox' : 'radio' ?>" disabled <?= $isSelected ? 'checked' : '' ?>>
                                    <span class="test-choice-mark"><?= e(test_user_results_choice_marker($choiceIndex++)) ?></span>
                                    <span><?= e($label) ?></span>
                                </label>
                            <?php endforeach; ?>
                            <?php if (!$selectedValues || !$hasVisibleSelection): ?>
                                <div class="answered-free-response"><span class="text-muted small">Respuesta</span><strong><?= e($selectedValues ? implode(', ', $selectedValues) : 'Sin respuesta') ?></strong></div>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="answered-free-response"><span class="text-muted small">Respuesta</span><strong><?= e($answer !== '' ? $answer : 'Sin respuesta') ?></strong></div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <?php
    }
}

if (!function_exists('test_activity_label')) {
    function test_activity_label(string $eventType): string
    {
        $labels = [
            'attempt_opened' => 'Intento abierto',
            'supervised_started' => 'Rendición supervisada iniciada',
            'attempt_completed' => 'Intento completado',
            'attempt_expired' => 'Intento expirado',
            'evaluation_opened' => 'Evaluacion abierta',
            'device_snapshot' => 'Dispositivo detectado',
            'evaluation_started' => 'Evaluacion iniciada',
            'evaluation_reopened' => 'Evaluacion reabierta',
            'evaluation_reopened_by_admin' => 'Evaluacion reabierta por administrador',
            'answer_saved' => 'Respuestas guardadas',
            'answer_changed' => 'Respuestas modificadas',
            'block_saved' => 'Bloque guardado',
            'evaluation_submitted' => 'Evaluacion enviada',
            'evaluation_expired' => 'Evaluacion expirada',
            'tab_hidden' => 'Pestana oculta',
            'tab_visible' => 'Pestana visible',
            'window_blurred' => 'Ventana sin foco',
            'window_focused' => 'Ventana con foco',
            'inactive_detected' => 'Inactividad detectada',
            'activity_resumed' => 'Actividad retomada',
            'fullscreen_entered' => 'Pantalla completa iniciada',
            'fullscreen_reentered' => 'Pantalla completa retomada',
            'fullscreen_denied' => 'Pantalla completa rechazada',
            'fullscreen_failed' => 'Pantalla completa no aplicada',
            'fullscreen_unavailable' => 'Pantalla completa no disponible',
            'fullscreen_exited' => 'Salida de pantalla completa',
            'suspicious_key_printscreen' => 'Tecla de captura detectada',
            'suspicious_key_print' => 'Intento de imprimir',
            'suspicious_key_save' => 'Intento de guardar pagina',
            'suspicious_key_copy' => 'Intento de copiar',
            'suspicious_key_devtools' => 'Intento de herramientas de desarrollo',
            'context_menu_blocked' => 'Menu contextual bloqueado',
            'copy_blocked' => 'Copia bloqueada',
            'cut_blocked' => 'Corte bloqueado',
            'paste_blocked' => 'Pegado bloqueado',
            'drag_blocked' => 'Arrastre bloqueado',
            'print_blocked' => 'Impresion bloqueada',
            'audio_visual_recording_started' => 'Control audiovisual iniciado',
            'audio_visual_consent_accepted' => 'Consentimiento audiovisual aceptado',
            'audio_visual_recording_interrupted' => 'Control audiovisual interrumpido',
            'audio_visual_recording_recovered' => 'Control audiovisual recuperado',
            'audio_visual_upload_started' => 'Carga de evidencia audiovisual iniciada',
            'audio_visual_upload_completed' => 'Evidencia audiovisual guardada',
            'audio_visual_upload_failed' => 'Fallo al guardar evidencia audiovisual',
            'audio_visual_risk' => 'Riesgo audiovisual registrado',
            'multiple_voice_possible' => 'Posible multiplicidad de voces',
            'audio_visual_screen_capture_completed' => 'Captura de pantalla guardada',
            'draft_saved' => 'Borrador guardado',
        ];

        return $labels[$eventType] ?? $eventType;
    }
}

if (!function_exists('test_activity_help')) {
    function test_activity_help(string $eventType): string
    {
        $help = [
            'attention_events' => 'Total de senales donde la persona pudo haber dejado de atender la evaluacion: pestana oculta, ventana sin foco, inactividad detectada o salida de pantalla completa.',
            'attempt_opened' => 'La persona abrió el intento de la evaluación.',
            'supervised_started' => 'Se inició el modo de rendición supervisada para la evaluación.',
            'attempt_completed' => 'La persona completó y envió el intento de la evaluación.',
            'attempt_expired' => 'El intento finalizó porque se agotó el tiempo disponible.',
            'evaluation_opened' => 'La persona abrio o cargo la pantalla de la evaluacion. Puede ocurrir antes de responder o al volver a entrar a la pagina.',
            'device_snapshot' => 'Datos tecnicos aproximados del navegador y dispositivo usado al abrir la evaluacion.',
            'evaluation_started' => 'La evaluacion paso desde asignada a iniciada por primera vez para esta sesion.',
            'evaluation_reopened' => 'La persona volvio a abrir una evaluacion que ya estaba iniciada y aun no finalizaba.',
            'evaluation_reopened_by_admin' => 'Un usuario autorizado reabrio una evaluacion expirada y reasigno un nuevo tiempo de respuesta.',
            'answer_saved' => 'Se guardaron respuestas sin detectar cambios sobre respuestas previamente almacenadas.',
            'answer_changed' => 'Se guardaron respuestas y al menos una era distinta a lo registrado anteriormente.',
            'block_saved' => 'Se guardo un bloque de preguntas en una evaluacion configurada por bloques.',
            'evaluation_submitted' => 'La persona envio la evaluacion para finalizarla.',
            'evaluation_expired' => 'La evaluacion finalizo porque se agoto el tiempo disponible.',
            'tab_hidden' => 'La pestana de la evaluacion quedo oculta. Suele ocurrir al cambiar de pestana, minimizar el navegador o enviar la app al fondo.',
            'tab_visible' => 'La pestana de la evaluacion volvio a estar visible para la persona.',
            'window_blurred' => 'La ventana del navegador perdio foco. Puede ocurrir al cambiar a otra ventana, otra app, la barra de direcciones o un dialogo del sistema.',
            'window_focused' => 'La ventana del navegador recupero foco despues de haberlo perdido.',
            'inactive_detected' => 'No se detecto interaccion durante un periodo relevante dentro de la evaluacion.',
            'activity_resumed' => 'Se detecto actividad nuevamente despues de un periodo de inactividad.',
            'fullscreen_entered' => 'La evaluacion entro a pantalla completa al iniciar el modo supervisado.',
            'fullscreen_reentered' => 'La persona volvio a pantalla completa despues de una salida o advertencia.',
            'fullscreen_denied' => 'El navegador o la persona rechazaron la solicitud de pantalla completa.',
            'fullscreen_failed' => 'No se pudo aplicar pantalla completa o la persona continuo con advertencia registrada.',
            'fullscreen_unavailable' => 'El dispositivo o navegador no declaro soporte para pantalla completa.',
            'fullscreen_exited' => 'La persona salio de pantalla completa durante la evaluacion.',
            'suspicious_key_printscreen' => 'Se detecto la tecla PrintScreen. Los navegadores no siempre permiten bloquearla.',
            'suspicious_key_print' => 'Se intento abrir impresion desde el teclado.',
            'suspicious_key_save' => 'Se intento guardar la pagina desde el teclado.',
            'suspicious_key_copy' => 'Se intento copiar contenido desde el teclado.',
            'suspicious_key_devtools' => 'Se intento abrir herramientas de desarrollo o inspeccion.',
            'context_menu_blocked' => 'Se bloqueo la apertura del menu contextual dentro de la evaluacion.',
            'copy_blocked' => 'Se bloqueo una accion de copiado dentro de la evaluacion.',
            'cut_blocked' => 'Se bloqueo una accion de corte dentro de la evaluacion.',
            'paste_blocked' => 'Se bloqueo una accion de pegado dentro de la evaluacion.',
            'drag_blocked' => 'Se bloqueo el arrastre de contenido dentro de la evaluacion.',
            'print_blocked' => 'Se detecto o bloqueo un intento de imprimir la evaluacion.',
            'audio_visual_recording_started' => 'Se inicio la captura de camara y microfono con consentimiento del usuario.',
            'audio_visual_recording_interrupted' => 'La captura audiovisual perdio una pista o dejo de entregar datos.',
            'audio_visual_recording_recovered' => 'La captura audiovisual recupero una pista.',
            'audio_visual_upload_started' => 'Se inicio la carga de un fragmento de evidencia audiovisual.',
            'audio_visual_upload_completed' => 'La evidencia audiovisual fue ensamblada y almacenada correctamente.',
            'audio_visual_upload_failed' => 'No fue posible guardar toda la evidencia audiovisual; revise el motivo registrado.',
            'audio_visual_risk' => 'Se registro una señal audiovisual para revision posterior.',
            'multiple_voice_possible' => 'Se detecto una posible multiplicidad de voces. La señal queda registrada como atencion para revision interna.',
            'draft_saved' => 'Se guardo un borrador con las respuestas disponibles.',
        ];

        return $help[$eventType] ?? 'Evento de actividad registrado durante la rendicion de la evaluacion.';
    }
}

if (!function_exists('test_activity_help_button')) {
    function test_activity_help_button(string $eventType, ?string $title = null): string
    {
        $label = $title ?: test_activity_label($eventType);

        return '<button class="btn btn-link btn-sm p-0 ms-1 activity-help-toggle" type="button" aria-label="Ayuda sobre ' . e($label) . '" data-bs-toggle="popover" data-bs-trigger="focus" data-bs-placement="top" data-bs-title="' . e($label) . '" data-bs-content="' . e(test_activity_help($eventType)) . '"><i class="bi bi-info-circle" aria-hidden="true"></i></button>';
    }
}

if (!function_exists('test_audio_visual_risk_label')) {
    function test_audio_visual_risk_label(?string $eventType): string
    {
        $labels = [
            'multiple_voice_possible' => 'Posible multiplicidad de voces',
            'audio_visual_reconnected' => 'Control audiovisual reconectado',
            'recording_upload_failed' => 'Fallo en carga de grabación',
            'camera_muted' => 'Cámara silenciada',
            'microphone_muted' => 'Micrófono silenciado',
            'camera_track_ended' => 'Cámara desconectada',
            'microphone_track_ended' => 'Micrófono desconectado',
            'voice_analysis_unavailable' => 'Detección de voces no disponible',
        ];

        return $labels[(string) $eventType] ?? 'Señal audiovisual registrada';
    }
}

if (!function_exists('test_audio_visual_severity_label')) {
    function test_audio_visual_severity_label(?string $severity): string
    {
        return ['info' => 'Información', 'attention' => 'Atención', 'risk' => 'Riesgo'][(string) $severity] ?? (string) $severity;
    }
}

if (!function_exists('test_activity_metadata_label')) {
    function test_activity_metadata_label(?string $metadata): string
    {
        $data = $metadata ? json_decode($metadata, true) : null;
        if (!is_array($data) || !$data) {
            return '';
        }

        $parts = [];
        if (isset($data['block'])) {
            $parts[] = 'Bloque ' . (int) $data['block'];
        }
        if (isset($data['answered_count'])) {
            $parts[] = (int) $data['answered_count'] . ' respuestas';
        }
        if (isset($data['changed_count']) && (int) $data['changed_count'] > 0) {
            $parts[] = (int) $data['changed_count'] . ' cambios';
        }
        if (isset($data['hidden_seconds'])) {
            $parts[] = (int) $data['hidden_seconds'] . ' s fuera';
        }
        if (isset($data['inactive_seconds'])) {
            $parts[] = (int) $data['inactive_seconds'] . ' s inactivo';
        }
        if (isset($data['remaining_seconds']) && $data['remaining_seconds'] !== '') {
            $parts[] = (int) $data['remaining_seconds'] . ' s restantes';
        }
        if (!empty($data['device_type']) || !empty($data['os']) || !empty($data['browser'])) {
            $device = trim(implode(' ', array_filter([
                !empty($data['device_type']) ? ucfirst((string) $data['device_type']) : '',
                !empty($data['os']) ? (string) $data['os'] : '',
            ])));
            $parts[] = trim($device . (!empty($data['browser']) ? ' · ' . (string) $data['browser'] : ''));
        }
        if (!empty($data['screen'])) {
            $parts[] = 'Pantalla ' . (string) $data['screen'];
        }
        if (!empty($data['viewport'])) {
            $parts[] = 'Ventana ' . (string) $data['viewport'];
        }
        if (!empty($data['timezone'])) {
            $parts[] = 'Zona ' . (string) $data['timezone'];
        }
        if (!empty($data['connection'])) {
            $parts[] = 'Conexion ' . (string) $data['connection'];
        }
        if (isset($data['duration_minutes'])) {
            $parts[] = 'Nuevo tiempo ' . (int) $data['duration_minutes'] . ' min';
        }
        if (!empty($data['authorized_by_name'])) {
            $parts[] = 'Autorizado por ' . (string) $data['authorized_by_name'];
        }
        if (!empty($data['authorized_by_profile'])) {
            $parts[] = 'Perfil autorizador ' . (string) $data['authorized_by_profile'];
        }
        if (!empty($data['authorized_by_email'])) {
            $parts[] = 'Correo autorizador ' . (string) $data['authorized_by_email'];
        }
        if (!empty($data['combo'])) {
            $parts[] = 'Combo ' . (string) $data['combo'];
        }
        if (!empty($data['reason'])) {
            $parts[] = 'Motivo ' . (string) $data['reason'];
        }

        return implode(' · ', $parts);
    }
}

if (!function_exists('test_user_results_attention_event_types')) {
    function test_user_results_attention_event_types(): array
    {
        return [
            'tab_hidden',
            'window_blurred',
            'inactive_detected',
            'fullscreen_exited',
            'fullscreen_denied',
            'fullscreen_failed',
            'fullscreen_unavailable',
            'suspicious_key_printscreen',
            'suspicious_key_print',
            'suspicious_key_save',
            'suspicious_key_copy',
            'suspicious_key_devtools',
            'context_menu_blocked',
            'copy_blocked',
            'cut_blocked',
            'paste_blocked',
            'drag_blocked',
            'print_blocked',
            'multiple_voice_possible',
        ];
    }
}

if (!function_exists('test_user_results_is_attention_event')) {
    function test_user_results_is_attention_event(string $eventType): bool
    {
        return in_array($eventType, test_user_results_attention_event_types(), true);
    }
}

if (!function_exists('test_user_results_activity_summary')) {
    function test_user_results_activity_summary(array $results): array
    {
        $summary = [
            'total' => 0,
            'evaluations_with_activity' => 0,
            'attention_events' => 0,
            'save_events' => 0,
            'first_at' => '',
            'last_at' => '',
            'by_event' => [],
            'by_instrument' => [],
        ];
        $saveTypes = ['answer_saved', 'answer_changed', 'block_saved'];

        foreach ($results as $result) {
            $session = $result['session'] ?? [];
            $events = $result['activityEvents'] ?? [];
            if ($events) {
                $summary['evaluations_with_activity']++;
            }

            $instrumentName = (string) ($session['instrument_name'] ?? 'Evaluacion');
            foreach ($events as $event) {
                $eventType = (string) ($event['event_type'] ?? '');
                $createdAt = (string) ($event['created_at'] ?? '');

                $summary['total']++;
                $summary['by_event'][$eventType] = ($summary['by_event'][$eventType] ?? 0) + 1;
                $summary['by_instrument'][$instrumentName] = ($summary['by_instrument'][$instrumentName] ?? 0) + 1;

                if (test_user_results_is_attention_event($eventType)) {
                    $summary['attention_events']++;
                }
                if (in_array($eventType, $saveTypes, true)) {
                    $summary['save_events']++;
                }
                if ($createdAt !== '' && ($summary['first_at'] === '' || $createdAt < $summary['first_at'])) {
                    $summary['first_at'] = $createdAt;
                }
                if ($createdAt !== '' && ($summary['last_at'] === '' || $createdAt > $summary['last_at'])) {
                    $summary['last_at'] = $createdAt;
                }
            }
        }

        arsort($summary['by_event']);
        arsort($summary['by_instrument']);

        return $summary;
    }
}

if (!function_exists('test_user_results_activity_rows')) {
    function test_user_results_activity_rows(array $results): array
    {
        $rows = [];

        foreach ($results as $result) {
            $session = $result['session'] ?? [];
            foreach (($result['activityEvents'] ?? []) as $event) {
                $event['instrument_name'] = (string) ($session['instrument_name'] ?? 'Evaluacion');
                $event['instrument_code'] = (string) ($session['instrument_code'] ?? '');
                $rows[] = $event;
            }
        }

        usort($rows, static function (array $a, array $b): int {
            return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        });

        return $rows;
    }
}

?>

<section class="page-header">
    <div>
        <p class="text-uppercase text-primary fw-bold small mb-1">Resultados usuario</p>
        <h1 class="fw-bold mb-1"><?= e((string) ($userResult['name'] ?? 'Usuario')) ?></h1>
        <p class="text-muted mb-0">
            <?= e((string) ($userResult['email'] ?? '')) ?>
            <?= !empty($userResult['company_name']) ? ' · ' . e((string) $userResult['company_name']) : '' ?>
            <?= trim((string) ($userResult['age'] ?? '')) !== '' ? ' · Edad: ' . e((string) $userResult['age']) : '' ?>
            <?= $process ? ' · Proceso: ' . e((string) ($process['name'] ?? '')) : '' ?>
        </p>
    </div>
</section>

<section class="card content-panel">
    <?php if ($progressActivities): ?>
        <?php require __DIR__ . '/partials/activity_status_help.php'; ?>
        <div class="mb-4">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                <div>
                    <h2 class="h5 fw-bold mb-1">Avance por test y evaluación</h2>
                    <p class="text-muted mb-0">Aquí puedes revisar qué actividades tiene asignadas la persona y cuánto ha respondido.</p>
                </div>
                <span class="badge text-bg-light border"><?= count($progressActivities) ?> actividades</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Actividad</th><th>Estado</th><th style="min-width:220px">Avance</th><th>Última actividad</th></tr></thead>
                    <tbody>
                    <?php foreach ($progressActivities as $activity): ?>
                        <?php
                        $activityStatus = (string) ($activity['status'] ?? 'assigned');
                        $activityTotal = (int) ($activity['total'] ?? 0);
                        $activityAnswered = (int) ($activity['answered'] ?? 0);
                        $activityPercent = $activityTotal > 0 ? min(100, (int) round(($activityAnswered / $activityTotal) * 100)) : ($activityStatus === 'completed' ? 100 : 0);
                        $activityStatusLabel = $sessionStatusLabels[$activityStatus] ?? ucfirst($activityStatus);
                        ?>
                        <tr>
                            <td><div class="fw-semibold"><?= e((string) ($activity['name'] ?? 'Actividad')) ?></div><small class="text-muted"><?= e((string) ($activity['type'] ?? '')) ?></small></td>
                            <td><span class="badge text-bg-light border"><?= e($activityStatusLabel) ?></span></td>
                            <td><div class="d-flex align-items-center gap-2"><div class="progress flex-grow-1" style="height:.45rem"><div class="progress-bar" style="width:<?= $activityPercent ?>%"></div></div><strong><?= $activityPercent ?>%</strong></div><small class="text-muted"><?= $activityAnswered ?> de <?= $activityTotal ?> preguntas respondidas</small></td>
                            <td class="text-muted small"><?= $activity['last_activity'] !== '' ? e((string) $activity['last_activity']) : 'Sin actividad' ?>
                                <?php if ($allowActivityReopen && in_array($activityStatus, ['completed', 'in_progress', 'expired'], true)): ?>
                                    <form method="post" class="mt-2 d-flex align-items-center gap-1" action="<?= e(app_url('tests/processes/' . secure_url_token((int) ($process['id'] ?? 0), 'test_process') . ($activity['kind'] === 'evaluation' ? '/reopen-expired-evaluation-assignment' : '/reopen-session'))) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <?php if ($activity['kind'] === 'evaluation'): ?><input type="hidden" name="form_id" value="<?= (int) ($activity['form_id'] ?? 0) ?>"><input type="hidden" name="user_id" value="<?= (int) ($activity['user_id'] ?? 0) ?>"><?php else: ?><input type="hidden" name="session_id" value="<?= (int) ($activity['session_id'] ?? 0) ?>"><?php endif; ?>
                                        <input class="form-control form-control-sm" style="width:78px" type="number" name="duration_minutes" min="1" max="120" value="30" required aria-label="Minutos adicionales (1 a 120)">
                                        <button class="btn btn-sm btn-outline-primary" type="submit" title="Reabrir con minutos adicionales"><i class="bi bi-unlock me-1"></i>Reabrir</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <hr class="mb-4">
    <?php endif; ?>
    <?php if ($results): ?>
    <div class="user-results-stack">
        <?php foreach ($results as $resultIndex => $result): ?>
            <?php
            $session = $result['session'] ?? [];
            $summary = $result['summary'] ?? [];
            $resultContext = $result['resultContext'] ?? [];
            $answeredItemsForResult = $result['answeredItems'] ?? [];
            $scaleMetrics = $resultContext['scale_metrics'] ?? [];
            $supportsCorrectAnswers = test_result_supports_correct_answers($result);
            $usesScaleColumns = test_user_results_uses_scale_columns($session);
            $activitySummary = test_user_results_activity_summary([$result]);
            $activityRows = test_user_results_activity_rows([$result]);
            $mediaEvidence = is_array($result['mediaEvidence'] ?? null) ? $result['mediaEvidence'] : null;
            $mediaEvidences = is_array($result['mediaEvidences'] ?? null) ? $result['mediaEvidences'] : ($mediaEvidence ? [$mediaEvidence] : []);
            $mediaEvidence = end($mediaEvidences) ?: null;
            $audioVisualRisks = is_array($result['audioVisualRisks'] ?? null) ? $result['audioVisualRisks'] : [];
            $screenCaptures = is_array($result['screenCaptures'] ?? null) ? $result['screenCaptures'] : [];
            $latestSegmentCaptures = $mediaEvidence ? array_values(array_filter($screenCaptures, static fn(array $capture): bool => (int) ($capture['evidence_id'] ?? 0) === (int) ($mediaEvidence['id'] ?? 0))) : [];
            $audioVisualRiskCounts = [];
            foreach ($audioVisualRisks as $risk) {
                $riskLabel = test_audio_visual_risk_label($risk['event_type'] ?? null);
                $audioVisualRiskCounts[$riskLabel] = ($audioVisualRiskCounts[$riskLabel] ?? 0) + 1;
            }
            $drawerId = 'user-activity-detail-drawer-' . ((int) ($session['id'] ?? 0) ?: ((int) $resultIndex + 1));
            $answerDrawerId = 'user-answer-detail-drawer-' . ((int) ($session['id'] ?? 0) ?: ((int) $resultIndex + 1));
            $videoDrawerId = 'user-video-detail-drawer-' . ((int) ($session['id'] ?? 0) ?: ((int) $resultIndex + 1));
            $resultExportUrl = !empty($session['id']) ? route_url('test-session.result-export', (int) $session['id']) : '#';
            ?>
            <details class="user-result-accordion" open>
                <summary class="user-result-accordion-summary">
                    <span><strong><?= e((string) ($session['instrument_name'] ?? 'Evaluacion')) ?></strong><small><?= e((string) ($session['instrument_code'] ?? '')) ?><?= !empty($session['completed_at']) ? ' · Finalizada: ' . e((string) $session['completed_at']) : '' ?></small></span>
                    <span class="badge text-bg-success">Completada</span>
                </summary>
            <article class="user-result-card">
                <div class="row g-3">
                    <div class="col-md-3">
                        <div class="result-metric">
                            <span class="result-metric-label">Eventos registrados</span>
                            <strong><?= (int) $activitySummary['total'] ?></strong>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="result-metric">
                            <span class="result-metric-label">Evaluaciones con actividad</span>
                            <strong><?= (int) $activitySummary['evaluations_with_activity'] ?></strong>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="result-metric">
                            <span class="result-metric-label">
                                Eventos de <span class="badge text-bg-warning activity-attention-badge">Atencion</span><?= test_activity_help_button('attention_events', 'Eventos de atencion') ?>
                            </span>
                            <strong><?= (int) $activitySummary['attention_events'] ?></strong>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="result-metric">
                            <span class="result-metric-label">Guardados/cambios</span>
                            <strong><?= (int) $activitySummary['save_events'] ?></strong>
                        </div>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle app-table">
                        <thead>
                            <tr>
                                <th>Primer evento</th>
                                <th>Ultimo evento</th>
                                <th>Eventos por tipo <span class="text-muted small fw-normal">(nombre y cantidad)</span></th>
                                <th>Ver detalle de acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><?= e((string) ($activitySummary['first_at'] ?: '-')) ?></td>
                                <td><?= e((string) ($activitySummary['last_at'] ?: '-')) ?></td>
                                <td>
                                    <?php if (!$activitySummary['by_event']): ?>
                                        -
                                    <?php else: ?>
                                        <?php foreach (array_slice($activitySummary['by_event'], 0, 5, true) as $eventType => $count): ?>
                                            <span class="badge text-bg-light border me-1 mb-1"><?= e(test_activity_label((string) $eventType)) ?>: <?= (int) $count ?><?= test_activity_help_button((string) $eventType) ?></span>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button
                                        class="btn btn-sm btn-outline-primary"
                                        type="button"
                                        data-import-row-drawer="#<?= e($drawerId) ?>"
                                        data-import-row-title="Detalle de acciones - <?= e((string) ($session['instrument_name'] ?? 'Evaluacion')) ?>"
                                    >
                                        <i class="bi bi-list-check me-1"></i> Ver detalle
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <?php foreach (array_slice($mediaEvidences, 0, -1) as $mediaSegment): ?>
                    <?php $segmentCaptures = array_values(array_filter($screenCaptures, static fn(array $capture): bool => (int) ($capture['evidence_id'] ?? 0) === (int) ($mediaSegment['id'] ?? 0))); ?>
                    <section class="border rounded p-3 mt-3"><div class="d-flex justify-content-between gap-2"><h4 class="h6 fw-bold mb-1">Control audiovisual · reapertura <?= (int) ($mediaSegment['segment_number'] ?? 1) ?></h4><span class="badge text-bg-secondary"><?= e(MediaContinuity::processingLabel($mediaSegment) ?: (['saved' => 'Video guardado', 'partial' => 'Video parcial', 'failed' => 'Video no guardado', 'uploading' => 'Carga no finalizada'][$mediaSegment['status'] ?? ''] ?? 'Sin estado')) ?></span></div><?php if (in_array((string) ($mediaSegment['status'] ?? ''), ['saved', 'partial'], true)): ?><video class="w-100 rounded border mt-2" controls preload="metadata" src="<?= e(route_url('test-session.media-evidence', (int) ($session['id'] ?? 0)) . '?evidence_id=' . (int) $mediaSegment['id']) ?>"></video><?php endif; ?><?php if ($segmentCaptures): ?><div class="row g-2 mt-2 capture-gallery"><?php foreach ($segmentCaptures as $capture): $captureUrl = route_url('test-session.media-screenshot-file', (int) ($session['id'] ?? 0)) . '?capture_id=' . (int) $capture['id']; ?><div class="col-6"><a href="<?= e($captureUrl) ?>" data-screen-capture-view><img class="img-fluid rounded border" loading="lazy" src="<?= e($captureUrl) ?>" alt="Captura <?= (int) $capture['capture_number'] ?>"></a></div><?php endforeach; ?></div><?php endif; ?></section>
                <?php endforeach; ?>
                <?php if ($mediaEvidences): ?>
                    <section class="border rounded p-3 mt-3 d-none">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                            <div>
                                <h4 class="h6 fw-bold mb-1">Control audiovisual</h4>
                                <p class="text-muted small mb-0">Evidencia audiovisual y señales registradas para revisión administrativa.</p>
                            </div>
                            <?php $mediaStatus = (string) ($mediaEvidence['status'] ?? ''); ?>
                            <span class="badge <?= $mediaStatus === 'saved' ? 'text-bg-success' : 'text-bg-warning' ?>">
                                <?= e(MediaContinuity::processingLabel($mediaEvidence) ?: (['saved' => 'Video guardado', 'partial' => 'Video parcial', 'failed' => 'Video no guardado', 'uploading' => 'Carga no finalizada'][$mediaStatus] ?? 'Sin estado')) ?>
                            </span>
                        </div>
                        <div class="row g-3 align-items-start">
                            <div class="col-12 col-lg-8">
                                <?php if (in_array($mediaStatus, ['saved', 'partial'], true)): ?>
                                    <div class="small fw-semibold mb-2">Grabación <?= (int) ($mediaEvidence['segment_number'] ?? 1) ?></div><video class="w-100 rounded border" controls preload="none" src="<?= e(route_url('test-session.media-evidence', (int) ($session['id'] ?? 0)) . '?evidence_id=' . (int) $mediaEvidence['id']) ?>"></video>
                                    <?php if ($latestSegmentCaptures): ?><div class="row g-2 mt-2 capture-gallery"><?php foreach ($latestSegmentCaptures as $capture): $captureUrl = route_url('test-session.media-screenshot-file', (int) ($session['id'] ?? 0)) . '?capture_id=' . (int) $capture['id']; ?><div class="col-6"><a href="<?= e($captureUrl) ?>" data-screen-capture-view><img class="img-fluid rounded border" loading="lazy" src="<?= e($captureUrl) ?>" alt="Captura <?= (int) $capture['capture_number'] ?>"></a></div><?php endforeach; ?></div><?php endif; ?>
                                    <div class="text-muted small mt-2">Tamaño: <?= e(number_format(((int) ($mediaEvidence['file_size'] ?? 0)) / 1048576, 2, ',', '.')) ?> MB · Duración: <?= (int) ($mediaEvidence['duration_seconds'] ?? 0) ?> s</div>
                                    <?php if ($mediaStatus === 'partial'): ?><div class="alert alert-warning mt-2 mb-0">Evidencia parcial: solo se unieron los fragmentos disponibles hasta el primer faltante.</div><?php endif; ?>
                                <?php else: ?>
                                    <div class="text-muted small"><?= e(MediaContinuity::processingLabel($mediaEvidence) ?: 'El video no quedó disponible para reproducción porque la carga no recibió confirmación final.') ?></div>
                                    <?php if (!empty($mediaEvidence['failure_reason'])): ?>
                                        <div class="text-muted small">Motivo: <?= e((string) $mediaEvidence['failure_reason']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($latestSegmentCaptures): ?><h5 class="h6 fw-bold mt-3">Capturas de pantalla (<?= count($latestSegmentCaptures) ?>)</h5><div class="row g-2 capture-gallery"><?php foreach ($latestSegmentCaptures as $capture): $captureUrl = route_url('test-session.media-screenshot-file', (int) ($session['id'] ?? 0)) . '?capture_id=' . (int) $capture['id']; ?><div class="col-6"><a href="<?= e($captureUrl) ?>" data-screen-capture-view><img class="img-fluid rounded border" loading="lazy" src="<?= e($captureUrl) ?>" alt="Captura <?= (int) $capture['capture_number'] ?>"></a></div><?php endforeach; ?></div><?php endif; ?>
                                    <?php if (in_array($mediaStatus, ['uploading', 'failed'], true)): ?><form method="post" action="<?= e(route_url('test-session.media-partial', (int) ($session['id'] ?? 0))) ?>" class="mt-2" onsubmit="return window.confirm('¿Deseas unir los fragmentos audiovisuales disponibles y ver la evidencia parcial?');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><button class="btn btn-sm btn-outline-warning" type="submit">Unir fragmentos disponibles y ver video parcial</button></form><?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <div class="col-12 col-lg-4">
                                <?php if ($audioVisualRisks): ?>
                                    <strong class="small">Señales audiovisuales para revisión</strong>
                                    <div class="text-muted small">Cada etiqueta agrupa la cantidad de veces que se registró esa señal durante la evaluación.</div>
                                    <div class="text-muted small mt-1">
                                        <?php foreach ($audioVisualRiskCounts as $riskLabel => $riskCount): ?>
                                            <span class="badge text-bg-light border me-1 mb-1"><?= e($riskLabel) ?>: <?= (int) $riskCount ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="text-muted small">No se registraron señales audiovisuales.</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>

                <?php if ($mediaEvidences): ?>
                    <template id="<?= e($videoDrawerId) ?>"><?php foreach ($mediaEvidences as $mediaSegment): $segmentCaptures = array_values(array_filter($screenCaptures, static fn(array $capture): bool => (int) ($capture['evidence_id'] ?? 0) === (int) ($mediaSegment['id'] ?? 0))); ?><div class="border rounded p-3 mt-3"><div class="d-flex justify-content-between gap-2"><h4 class="h6 fw-bold mb-1">Grabación <?= (int) ($mediaSegment['segment_number'] ?? 1) ?></h4><span class="badge text-bg-light border"><?= e(MediaContinuity::processingLabel($mediaSegment) ?: (['saved' => 'Video guardado', 'partial' => 'Video parcial', 'failed' => 'Video no guardado', 'uploading' => 'Carga no finalizada'][$mediaSegment['status'] ?? ''] ?? 'Sin estado')) ?></span></div><?php if (in_array((string) ($mediaSegment['status'] ?? ''), ['saved', 'partial'], true)): ?><video class="w-100 rounded border mt-2" controls preload="metadata" src="<?= e(route_url('test-session.media-evidence', (int) ($session['id'] ?? 0)) . '?evidence_id=' . (int) $mediaSegment['id']) ?>"></video><?php else: ?><p class="text-muted small mt-2 mb-0">El video no está disponible para reproducción.</p><?php endif; ?><?php if ($segmentCaptures): ?><h5 class="h6 fw-bold mt-3">Capturas de pantalla (<?= count($segmentCaptures) ?>)</h5><div class="row g-2 capture-gallery"><?php foreach ($segmentCaptures as $capture): $captureUrl = route_url('test-session.media-screenshot-file', (int) ($session['id'] ?? 0)) . '?capture_id=' . (int) $capture['id']; ?><div class="col-6"><a href="<?= e($captureUrl) ?>" data-screen-capture-view><img class="img-fluid rounded border" loading="lazy" src="<?= e($captureUrl) ?>" alt="Captura <?= (int) $capture['capture_number'] ?>"></a></div><?php endforeach; ?></div><?php else: ?><p class="text-muted small mt-2 mb-0">No hay capturas registradas para este segmento.</p><?php endif; ?></div><?php endforeach; ?><div class="import-drawer-actions"><button class="btn btn-outline-secondary" type="button" data-app-drawer-close>Cerrar</button></div></template>
                <?php endif; ?>

                <template id="<?= e($drawerId) ?>">
                    <div class="drawer-detail-heading">
                        <p class="text-uppercase text-primary fw-bold small mb-1">Registro de actividades</p>
                        <h3 class="h5 fw-bold mb-1">Detalle de acciones</h3>
                        <p class="text-muted mb-0"><?= e((string) ($session['instrument_name'] ?? 'Evaluacion')) ?></p>
                    </div>

                    <?php if (!$activityRows): ?>
                        <p class="text-muted mb-0">Sin actividad registrada para esta evaluacion.</p>
                    <?php else: ?>
                        <div class="table-responsive mt-3">
                            <table class="table table-hover align-middle app-table">
                                <thead>
                                    <tr>
                                        <th>Evento</th>
                                        <th>Fecha</th>
                                        <th>Detalle</th>
                                        <th>IP</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($activityRows as $event): ?>
                                        <?php
                                        $eventType = (string) ($event['event_type'] ?? '');
                                        $metadataLabel = test_activity_metadata_label($event['metadata'] ?? null);
                                        $isAttentionEvent = test_user_results_is_attention_event($eventType);
                                        ?>
                                        <tr>
                                            <td class="fw-semibold">
                                                <div class="activity-event-title">
                                                    <span><?= e(test_activity_label($eventType)) ?><?= test_activity_help_button($eventType) ?></span>
                                                    <?php if ($isAttentionEvent): ?>
                                                        <span class="badge text-bg-warning activity-attention-badge">Atencion</span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td><?= e((string) ($event['created_at'] ?? '')) ?></td>
                                            <td><?= $metadataLabel !== '' ? e($metadataLabel) : '-' ?></td>
                                            <td><?= e((string) ($event['ip_address'] ?? '-')) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <div class="import-drawer-actions">
                        <button class="btn btn-outline-secondary" type="button" data-app-drawer-close>Cerrar</button>
                    </div>
                </template>

                <template id="<?= e($answerDrawerId) ?>">
                    <?php test_user_results_answer_detail_html($answeredItemsForResult); ?>

                    <div class="import-drawer-actions">
                        <button class="btn btn-outline-secondary" type="button" data-app-drawer-close>Cerrar</button>
                    </div>
                </template>

                <?php if (!$summary): ?>
                    <p class="text-muted mb-0">No hay resumen calculado para esta evaluacion.</p>
                <?php else: ?>
                    <div class="d-flex flex-wrap justify-content-end gap-2 mb-3">
                        <?php if ($mediaEvidences): ?><button class="btn btn-outline-primary" type="button" data-import-row-drawer="#<?= e($videoDrawerId) ?>" data-import-row-title="Evidencia audiovisual - <?= e((string) ($session['instrument_name'] ?? 'Evaluacion')) ?>"><i class="bi bi-camera-video me-1"></i> Ver videos y capturas</button><?php endif; ?>
                        <button
                            class="btn btn-outline-primary"
                            type="button"
                            data-import-row-drawer="#<?= e($answerDrawerId) ?>"
                            data-import-row-title="Detalle - <?= e((string) ($session['instrument_name'] ?? 'Evaluacion')) ?>"
                        >
                            <i class="bi bi-ui-checks-grid me-1"></i> Ver Respuestas
                        </button>
                    </div>
                <?php endif; ?>

                <?php if ($summary && $usesScaleColumns): ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle app-table">
                            <thead>
                                <tr>
                                    <?php foreach ($summary as $row): ?>
                                        <th>
                                            <div><?= e((string) ($row['name'] ?? $row['scale'] ?? 'Escala')) ?></div>
                                            <div class="text-muted small"><code><?= e((string) ($row['scale'] ?? 'general')) ?></code></div>
                                            <?php if ((string) ($session['instrument_code'] ?? '') === 'ticl_barratt'): ?>
                                                <div class="text-muted small">Puntaje bruto</div>
                                            <?php endif; ?>
                                        </th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <?php foreach ($summary as $row): ?>
                                        <td class="fw-semibold"><?= e(test_user_results_scale_value($session, $row)) ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                <?php elseif ($summary): ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle app-table">
                            <thead>
                                <tr>
                                    <th>Escala</th>
                                    <th>Respuestas Correctas</th>
                                    <th>Respondidos</th>
                                    <th>Puntaje bruto</th>
                                    <th>Puntaje ajustado</th>
                                    <th>Transformado</th>
                                    <th>Percentil</th>
                                    <th>Clasificacion</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($summary as $row): ?>
                                    <?php
                                    $metricKey = !empty($row['scale_id']) ? 'id:' . (int) $row['scale_id'] : 'scale:' . (string) ($row['scale'] ?? 'general');
                                    $rowMetrics = $scaleMetrics[$metricKey] ?? $scaleMetrics['scale:' . (string) ($row['scale'] ?? 'general')] ?? [];
                                    $answeredCount = (int) ($rowMetrics['answered_items'] ?? $row['answered'] ?? 0);
                                    $totalItems = (int) ($rowMetrics['total_items'] ?? $answeredCount);
                                    $correctItems = $rowMetrics['correct_items'] ?? null;
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold"><?= e($row['name'] ?? $row['scale']) ?></div>
                                            <div class="text-muted small"><code><?= e((string) ($row['scale'] ?? 'general')) ?></code></div>
                                        </td>
                                        <td><?= $supportsCorrectAnswers && $correctItems !== null ? (int) $correctItems : '-' ?></td>
                                        <td><?= (int) $answeredCount ?> / <?= (int) $totalItems ?></td>
                                        <td><?= e((string) round((float) ($row['raw_score'] ?? $row['score'] ?? 0), 2)) ?></td>
                                        <td><?= array_key_exists('adjusted_score', $row) && $row['adjusted_score'] !== null ? e((string) round((float) $row['adjusted_score'], 2)) : '-' ?></td>
                                        <td><?= e((string) ($row['transformed_score'] ?? '-')) ?></td>
                                        <td><?= e((string) ($row['percentile'] ?? '-')) ?></td>
                                        <td><?= e((string) ($row['classification'] ?? '-')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </article>
            </details>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($evaluationResults): ?>
        <div class="<?= $results ? 'mt-4 pt-4 border-top' : '' ?>">

            <div class="user-results-stack">
                <?php foreach ($evaluationResults as $evaluationResult): ?>
                    <?php
                    $attempt = $evaluationResult['attempt'] ?? [];
                    $form = $evaluationResult['form'] ?? [];
                    $questions = $evaluationResult['questions'] ?? [];
                    $answers = $evaluationResult['answers'] ?? [];
                    $events = $evaluationResult['activityEvents'] ?? [];
                    $media = array_values($evaluationResult['mediaEvidence'] ?? []);
                    $risks = $evaluationResult['audioVisualRisks'] ?? [];
                    $risks = array_values(array_filter($risks, static fn(array $risk): bool => (string) ($risk['event_type'] ?? '') !== 'multiple_voice_possible'));
                    $screenCaptures = is_array($evaluationResult['screenCaptures'] ?? null) ? $evaluationResult['screenCaptures'] : [];
                    $evaluationStatus = (string) ($attempt['status'] ?? 'completed');
                    $evaluationName = (string) ($form['title'] ?? $attempt['form_title'] ?? 'Evaluación');
                    $activityResult = ['session' => ['instrument_name' => $evaluationName], 'activityEvents' => $events];
                    $activitySummary = test_user_results_activity_summary([$activityResult]);
                    $activityRows = test_user_results_activity_rows([$activityResult]);
                    $attemptId = (int) ($attempt['id'] ?? 0);
                    $activityDrawerId = 'evaluation-activity-detail-drawer-' . $attemptId;
                    $answerDrawerId = 'evaluation-answer-detail-drawer-' . $attemptId;
                    $videoDrawerId = 'evaluation-video-detail-drawer-' . $attemptId;
                    ?>
                    <details class="user-result-accordion">
                        <summary class="user-result-accordion-summary">
                            <span><strong><?= e($evaluationName) ?></strong><small><?= e(['assessment' => 'Evaluación', 'survey' => 'Encuesta'][(string) ($attempt['form_type'] ?? 'assessment')] ?? 'Evaluación') ?><?= !empty($attempt['completed_at']) ? ' · Finalizada: ' . e((string) $attempt['completed_at']) : '' ?></small></span>
                            <span class="badge text-bg-<?= $evaluationStatus === 'completed' ? 'success' : 'light border' ?>"><?= e($sessionStatusLabels[$evaluationStatus] ?? ucfirst($evaluationStatus)) ?></span>
                        </summary>
                    <article class="user-result-card">
                        <div class="row g-3 mb-3">
                            <?php if (($attempt['form_type'] ?? '') === 'assessment'): ?>
                                <div class="col-12 col-md-3"><div class="result-metric"><span class="result-metric-label">Nota</span><strong><?= number_format((float) ($attempt['final_score'] ?? 0), 2, ',', '.') ?></strong></div></div>
                            <?php endif; ?>
                            <div class="col-12 col-md-3"><div class="result-metric"><span class="result-metric-label">Respuestas<?= test_activity_help_button('answer_saved', 'Respuestas registradas') ?></span><strong><?= count($answers) ?></strong></div></div>
                            <div class="col-12 col-md-3"><div class="result-metric"><span class="result-metric-label">Eventos registrados<?= test_activity_help_button('evaluation_opened', 'Eventos registrados') ?></span><strong><?= (int) $activitySummary['total'] ?></strong></div></div>
                            <div class="col-12 col-md-3"><div class="result-metric"><span class="result-metric-label">Atención<?= test_activity_help_button('attention_events', 'Eventos de atención') ?></span><strong><?= (int) $activitySummary['attention_events'] ?></strong></div></div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle app-table"><thead><tr><th>Primer evento</th><th>Último evento</th><th>Eventos por tipo <span class="text-muted small fw-normal">(nombre y cantidad)</span></th><th>Acciones</th></tr></thead>
                                <tbody><tr><td><?= e((string) ($activitySummary['first_at'] ?: '-')) ?></td><td><?= e((string) ($activitySummary['last_at'] ?: '-')) ?></td><td><?php if (!$activitySummary['by_event']): ?>-<?php else: ?><?php foreach (array_slice($activitySummary['by_event'], 0, 5, true) as $eventType => $count): ?><span class="badge text-bg-light border me-1 mb-1"><?= e(test_activity_label((string) $eventType)) ?>: <?= (int) $count ?><?= test_activity_help_button((string) $eventType) ?></span><?php endforeach; ?><?php endif; ?></td><td><div class="d-flex flex-wrap gap-2"><button class="btn btn-sm btn-outline-primary" type="button" data-import-row-drawer="#<?= e($activityDrawerId) ?>" data-import-row-title="Detalle de actividades - <?= e($evaluationName) ?>"><i class="bi bi-list-check me-1"></i> Ver detalle</button><button class="btn btn-sm btn-outline-primary" type="button" data-import-row-drawer="#<?= e($answerDrawerId) ?>" data-import-row-title="Respuestas - <?= e($evaluationName) ?>"><i class="bi bi-ui-checks-grid me-1"></i> Ver respuestas</button><?php if ($media || $screenCaptures): ?><button class="btn btn-sm btn-outline-primary" type="button" data-import-row-drawer="#<?= e($videoDrawerId) ?>" data-import-row-title="Evidencia audiovisual - <?= e($evaluationName) ?>"><i class="bi bi-camera-video me-1"></i> Ver evidencia</button><?php endif; ?></div></td></tr></tbody>
                            </table>
                        </div>

                        <template id="<?= e($activityDrawerId) ?>"><div class="drawer-detail-heading"><p class="text-uppercase text-primary fw-bold small mb-1">Registro de actividades</p><h3 class="h5 fw-bold mb-1">Detalle de acciones</h3><p class="text-muted mb-0"><?= e($evaluationName) ?></p></div><?php if (!$activityRows): ?><p class="text-muted mt-3 mb-0">Sin actividad registrada para esta evaluación.</p><?php else: ?><div class="table-responsive mt-3"><table class="table table-hover align-middle app-table"><thead><tr><th>Evento</th><th>Fecha</th><th>Detalle</th><th>IP</th></tr></thead><tbody><?php foreach ($activityRows as $event): ?><?php $metadata = test_activity_metadata_label($event['metadata'] ?? null); ?><tr><td class="fw-semibold"><?= e(test_activity_label((string) ($event['event_type'] ?? 'Evento'))) ?><?= test_activity_help_button((string) ($event['event_type'] ?? 'Evento')) ?></td><td><?= e((string) ($event['created_at'] ?? '')) ?></td><td><?= $metadata !== '' ? e($metadata) : '-' ?></td><td><?= e((string) ($event['ip_address'] ?? '-')) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?><div class="import-drawer-actions"><button class="btn btn-outline-secondary" type="button" data-app-drawer-close>Cerrar</button></div></template>

                        <template id="<?= e($answerDrawerId) ?>">
                            <?php test_user_results_evaluation_answer_detail_html($questions, $answers); ?>
                            <div class="import-drawer-actions"><button class="btn btn-outline-secondary" type="button" data-app-drawer-close>Cerrar</button></div>
                        </template>

                        <?php if ($media || $screenCaptures): ?><template id="<?= e($videoDrawerId) ?>"><?php foreach ($media as $mediaSegment): ?><?php $mediaStatus = (string) ($mediaSegment['status'] ?? ''); ?><div class="border rounded p-3 mt-3"><h4 class="h6 fw-bold mb-2">Grabación <?= (int) ($mediaSegment['segment_number'] ?? 1) ?></h4><?php if (in_array($mediaStatus, ['saved', 'partial'], true)): ?><video class="w-100 rounded border" controls preload="metadata" src="<?= e(route_url('evaluation-surveys.attempt.media.evidence', $attemptId) . '?evidence_id=' . (int) $mediaSegment['id']) ?>"></video><p class="text-muted small mt-2 mb-0">Duración: <?= (int) ($mediaSegment['duration_seconds'] ?? 0) ?> segundos.</p><?php if ($mediaStatus === 'partial'): ?><div class="alert alert-warning mt-2 mb-0">Evidencia parcial.</div><?php endif; ?><?php else: ?><div class="alert alert-warning mb-2"><strong><?= e(MediaContinuity::processingLabel($mediaSegment) ?: 'Evidencia pendiente de procesamiento.') ?></strong><br><span class="small"><?php if (!empty($mediaSegment['processing_job_status'])): ?>Job automático: <?= e((string) $mediaSegment['processing_job_status']) ?><?php else: ?>No existe un job automático asociado a esta evidencia.<?php endif; ?><?php if (!empty($mediaSegment['processing_job_error'])): ?><br><?= e((string) $mediaSegment['processing_job_error']) ?><?php endif; ?></span></div><form method="post" action="<?= e(route_url('evaluation-surveys.attempt.media.process', $attemptId)) ?>" class="d-inline"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="evidence_id" value="<?= (int) $mediaSegment['id'] ?>"><input type="hidden" name="return_url" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? '')) ?>"><button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-arrow-repeat me-1"></i>Procesar evidencia ahora</button></form><?php endif; ?><?php $segmentCaptures = array_values(array_filter($screenCaptures, static fn(array $capture): bool => (int) ($capture['evidence_id'] ?? 0) === (int) ($mediaSegment['id'] ?? 0))); ?><?php if ($segmentCaptures): ?><h5 class="h6 fw-bold mt-3">Capturas de pantalla (<?= count($segmentCaptures) ?>)</h5><div class="row g-2 capture-gallery"><?php foreach ($segmentCaptures as $capture): $captureUrl = route_url('evaluation-surveys.attempt.media.screenshot-file', $attemptId) . '?capture_id=' . (int) $capture['id']; ?><div class="col-6"><a href="<?= e($captureUrl) ?>" data-screen-capture-view><img class="img-fluid rounded border" loading="lazy" src="<?= e($captureUrl) ?>" alt="Captura <?= (int) $capture['capture_number'] ?>"></a></div><?php endforeach; ?></div><?php endif; ?></div><?php endforeach; ?><div class="import-drawer-actions"><button class="btn btn-outline-secondary" type="button" data-app-drawer-close>Cerrar</button></div></template><?php endif; ?>
                    </article>
                    </details>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</section>
