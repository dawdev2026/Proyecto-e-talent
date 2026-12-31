<?php
declare(strict_types=1);

/**
 * El llamador bloquea primero la sesión o el intento por su clave primaria.
 * Así no hace falta bloquear huecos para preguntas todavía sin respuesta.
 */
final class AssessmentAnswerWriter
{
    public static function tests(Database $db, int $sessionId, array $answers, bool $withScores): void
    {
        self::write($db, 'test_answers', 'session_id', 'item_id', $sessionId, $answers, $withScores);
    }

    public static function evaluations(Database $db, int $attemptId, array $answers): void
    {
        self::write($db, 'evaluation_survey_answers', 'attempt_id', 'question_id', $attemptId, $answers, true);
    }

    /** @param array<int,array{0:?string,1:?float}> $answers Valores y puntajes por pregunta. */
    private static function write(Database $db, string $table, string $owner, string $question, int $id, array $answers, bool $withScores): void
    {
        if (!$answers) {
            return;
        }

        // Un upsert sobre la clave secundaria también reserva IDs nuevos para
        // filas existentes. Separar ambos grupos evita esa contención en MySQL 5.7.
        // Un borrador parcial solo necesita comparar las respuestas recibidas.
        // Para entregas grandes se conserva una única lectura por propietario.
        $sql = "SELECT id, $question, answer_value, score_value FROM $table WHERE $owner = ?";
        $params = [$id];
        if (count($answers) <= 100) {
            $sql .= " AND $question IN (" . implode(',', array_fill(0, count($answers), '?')) . ')';
            $params = array_merge($params, array_keys($answers));
        }
        $existing = $db->fetchAll($sql, $params);
        $updates = [];
        foreach ($existing as $row) {
            $key = (int) $row[$question];
            if (!isset($answers[$key])) {
                continue;
            }
            $writeScore = $withScores && ($answers[$key][1] !== null || $row['score_value'] !== null);
            if ($writeScore || $answers[$key][0] !== $row['answer_value']) {
                $updates[(int) $row['id']] = $answers[$key];
            }
            unset($answers[$key]);
        }

        ksort($updates, SORT_NUMERIC);
        foreach (array_chunk($updates, 100, true) as $batch) {
            $cases = implode(' ', array_fill(0, count($batch), 'WHEN ? THEN ?'));
            $ids = implode(',', array_fill(0, count($batch), '?'));
            $values = $scores = [];
            foreach ($batch as $rowId => [$answer, $score]) {
                array_push($values, $rowId, $answer);
                if ($withScores) {
                    array_push($scores, $rowId, $score);
                }
            }
            $set = "answer_value = CASE id $cases END";
            if ($withScores) {
                $set .= ", score_value = CASE id $cases END";
            }
            $db->execute("UPDATE $table SET $set WHERE $owner = ? AND id IN ($ids)",
                array_merge($values, $scores, [$id], array_keys($batch)));
        }

        ksort($answers, SORT_NUMERIC);
        foreach (array_chunk($answers, 100, true) as $batch) {
            $params = [];
            foreach ($batch as $key => [$answer, $score]) {
                array_push($params, $id, $key, $answer, $score);
            }
            $tuples = implode(',', array_fill(0, count($batch), '(?, ?, ?, ?)'));
            $db->execute("INSERT INTO $table ($owner, $question, answer_value, score_value) VALUES $tuples", $params);
        }
    }
}
