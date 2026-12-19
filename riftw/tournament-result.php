<?php
function tournamentResultCode($value): ?string
{
    $code = trim((string)$value);
    if ($code === '' || preg_match('/^0+$/D', $code)) return null;
    if (!preg_match('/^[0-9]{1,6}$/D', $code)) {
        throw new InvalidArgumentException('戰績代碼必須為一至六位數字');
    }
    return str_pad($code, 6, '0', STR_PAD_LEFT);
}

function tournamentResultHtml(PDO $db, string $code): ?string
{
    $stmt = $db->prepare('SELECT html FROM TOURNAMENT_RESULT WHERE code = ?');
    $stmt->execute([$code]);
    $html = $stmt->fetchColumn();
    return $html === false ? null : $html;
}
