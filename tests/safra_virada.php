<?php
/**
 * Golden da virada da safra comercial (SafraService). Sem banco: só o cálculo
 * da próxima safra e do nome — a virada em si (criar, marcar, herdar potencial,
 * realocar lançamentos) é coberta pelo smoke test, que confere que a safra
 * atual do sistema contém a data de hoje.
 *   php tests/safra_virada.php
 */
require __DIR__ . '/../app/Services/SafraService.php';

use App\Services\SafraService as S;

$falhas = 0;
function chk($got, $esp, string $nome): void
{
    global $falhas;
    $ok = $got === $esp;
    printf("  [%s] %-52s got=%s\n", $ok ? 'OK ' : 'XXX', $nome, json_encode($got, JSON_UNESCAPED_UNICODE));
    if (!$ok) {
        printf("        esperado=%s\n", json_encode($esp, JSON_UNESCAPED_UNICODE));
        $falhas++;
    }
}
$safra = fn (string $i, string $f): array => ['data_inicio' => $i, 'data_fim' => $f];

echo "=== próxima safra: começa no dia seguinte e dura um ano ===\n";
chk(S::proxima($safra('2025-09-01', '2026-08-31')),
    ['nome' => '2026/27', 'data_inicio' => '2026-09-01', 'data_fim' => '2027-08-31'], '2025/26 → 2026/27 (o caso de produção)');
chk(S::proxima($safra('2026-09-01', '2027-08-31')),
    ['nome' => '2027/28', 'data_inicio' => '2027-09-01', 'data_fim' => '2028-08-31'], 'safra que atravessa 29/02/2028');
chk(S::proxima($safra('2027-03-01', '2028-02-29')),
    ['nome' => '2028/29', 'data_inicio' => '2028-03-01', 'data_fim' => '2029-02-28'], 'anterior termina em 29/02 (não escorrega p/ março)');
chk(S::proxima($safra('2031-03-01', '2032-02-29')),
    ['nome' => '2032/33', 'data_inicio' => '2032-03-01', 'data_fim' => '2033-02-28'], 'idem, outro bissexto');
chk(S::proxima($safra('2026-01-01', '2026-12-31')),
    ['nome' => '2027', 'data_inicio' => '2027-01-01', 'data_fim' => '2027-12-31'], 'safra de ano civil → nome "2027"');
chk(S::proxima($safra('2099-09-01', '2100-08-31')),
    ['nome' => '2100/01', 'data_inicio' => '2100-09-01', 'data_fim' => '2101-08-31'], 'virada de século');

echo "=== encadeadas: nunca sobra nem falta dia entre as safras ===\n";
$s = $safra('2025-09-01', '2026-08-31');
$ok = true;
for ($i = 0; $i < 12; $i++) {
    $p = S::proxima($s);
    $ok = $ok && $p['data_inicio'] === date('Y-m-d', strtotime($s['data_fim'] . ' +1 day'))
        && substr($p['data_inicio'], 4) === '-09-01' && substr($p['data_fim'], 4) === '-08-31';
    $s = $p;
}
chk($ok, true, '12 safras seguidas, sempre 01/09 a 31/08');
chk($s['nome'], '2037/38', '12ª safra depois de 2025/26');

echo "=== nome ===\n";
chk(S::nome('2026-09-01', '2027-08-31'), '2026/27', 'dois anos');
chk(S::nome('2027-01-01', '2027-12-31'), '2027', 'um ano só');

echo $falhas ? "\n>>> SAFRA: {$falhas} FALHA(S) <<<\n" : "\n>>> GOLDEN SAFRA: TODOS PASSARAM <<<\n";
exit($falhas ? 1 : 0);
