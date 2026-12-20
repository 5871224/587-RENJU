<?php
declare(strict_types=1);

function historyGrades(PDO $db): array {
    return $db->query('SELECT grade_name,grade_value FROM GRADE ORDER BY grade_value>0 DESC,ABS(grade_value)')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function historyGrade(array $grades, string $input): array {
    $label = mb_convert_kana(trim($input), 'N', 'UTF-8');
    if (!isset($grades[$label])) throw new RuntimeException('請選擇有效的段級。');
    return [$label, (int)$grades[$label]];
}

function historyPerson(PDO $db, $value, string $role): string {
    $id = filter_var($value, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) throw new RuntimeException($role . '須填寫棋士代號。');
    $stmt = $db->prepare('SELECT player_name FROM PLAYER WHERE player_id=?');
    $stmt->execute([$id]);
    $name = $stmt->fetchColumn();
    if ($name === false) throw new RuntimeException($role . '的棋士代號不存在。');
    return $name;
}

// 比賽列表外的段級與歷程也可登錄。三個名人角色各自對應棋士。
function historyFields(PDO $db, string $table, array $fields, array $original): array {
    $tour = trim((string)($fields['賽號'] ?? ''));
    if ($table !== 'MEIJIN' && ($tour === '' || $tour === '0')) {
        $fields['賽號'] = '';
    } else {
        $check = $db->prepare('SELECT 1 FROM TOURNAMENT WHERE tournament_id=?');
        if (!ctype_digit($tour) || (int)$tour < 1) throw new RuntimeException('請填寫有效賽號。');
        $check->execute([$tour]);
        if (!$check->fetchColumn()) throw new RuntimeException('賽號不存在，列表外的段級或歷程請留空。');
    }
    if ($table === 'MEIJIN') {
        foreach (['衛冕者','挑戰者','名人'] as $role) {
            $id = trim((string)($fields[$role] ?? ''));
            if ($role !== '名人' && ($id === '' || $id === '0')) {
                $fields[$role] = '';
                continue;
            }
            historyPerson($db, $id, $role);
        }
        return $fields;
    }

    $fields['姓名'] = historyPerson($db, $fields['代號'] ?? null, '棋士');
    if ($table === 'DEN') {
        [$fields['段位'], $fields['段數']] = historyGrade(historyGrades($db), (string)($fields['段位'] ?? ''));
    }
    if ($original) historyKeepSnapshot($db, $table, $fields, (int)$original['序號']);
    return $fields;
}

function historyKeepSnapshot(PDO $db, string $table, array &$fields, int $id): void {
    $old = $db->prepare('SELECT 代號 FROM UI_' . $table . ' WHERE 序號=?');
    $old->execute([$id]);
    if ((int)$old->fetchColumn() === (int)$fields['代號']) unset($fields['姓名']);
}

function rankDerivedField(string $table, string $column): bool {
    return ($table === 'GAME' && in_array($column, ['對局編號','對局類型'], true))
        || (in_array($table, ['DEN','SUMMARY'], true) && in_array($column, ['姓名','段數'], true));
}
