<?php

namespace App\Services;

use App\Core\Database;

/**
 * Safra COMERCIAL (tabela `safras`): a que carimba pedidos, compras, plantios,
 * planos de safra e oportunidades, e que serve de base para potencial x
 * realizado, gap de recompra e risco de churn.
 *
 * Até dez/2026 a safra "atual" era só uma marca fixa do seed (2025/26) — ninguém
 * a virava, e desde 01/09/2026 tudo era lançado na safra que já tinha acabado.
 * Aqui a virada é AUTOMÁTICA, pelo calendário: quando a safra marcada termina,
 * a seguinte é criada (anual, começando no dia seguinte ao fim da anterior) e
 * passa a ser a atual, na primeira requisição depois da data.
 *
 * Na virada:
 *  - o que foi lançado já DENTRO do período da safra nova, mas carimbado com uma
 *    safra anterior (virada atrasada), é realocado para a safra certa;
 *  - o POTENCIAL de compra é herdado da safra anterior como ponto de partida
 *    (não há tela para digitá-lo — vem do seed/ERP; sem herdar, potencial x
 *    realizado, funil e CAP ficariam vazios até a próxima carga);
 *  - o PLANO DE SAFRA não é herdado: é intenção de plantio da safra, e a ficha
 *    mostra o da safra anterior como referência para o técnico informar o novo.
 *
 * (Não confundir com `talhoes.safra`/`plantios.safra`, o texto "AAAA/AAAA" que o
 * técnico informa no plantio — v51.)
 */
class SafraService
{
    /** Trava nomeada do MySQL: só uma requisição vira a safra por vez. */
    private const TRAVA = 'crm_virar_safra';

    /** Teto de safras criadas numa virada (banco parado há décadas não entra em laço). */
    private const MAX_POR_VIRADA = 30;

    /**
     * A safra comercial que contém $hoje (padrão: a data do servidor), virando-a
     * se for preciso. Caminho normal = 1 consulta e nenhuma escrita. Null só se
     * a tabela `safras` estiver vazia.
     */
    public static function garantirAtual(?string $hoje = null): ?array
    {
        $hoje ??= date('Y-m-d');
        $marcada = self::marcada();
        if ($marcada !== null && self::contem($marcada, $hoje)) {
            return $marcada;
        }
        try {
            $r = self::virar($hoje);
        } catch (\Throwable $e) {
            // A virada nunca derruba a requisição: segue com a safra marcada e registra.
            error_log('[CRM] Virada de safra falhou: ' . $e->getMessage());
            return self::marcada() ?? $marcada;
        }
        if ($r['resumo'] !== null) {
            // Fora da trava e da transação: o aviso dispara push e não deve segurar ninguém.
            auditar('virar', 'safra', (int) $r['safra']['id'], $r['resumo']);
            self::avisarAdministradores($r['safra'], $r['realocados'], $r['herdados']);
        }
        return $r['safra'];
    }

    /** Próxima safra depois de $safra: começa no dia seguinte ao fim dela e dura um ano. */
    public static function proxima(array $safra): array
    {
        $inicio = date('Y-m-d', strtotime($safra['data_fim'] . ' +1 day'));
        $fim = date('Y-m-d', strtotime($inicio . ' +1 year -1 day'));
        return ['nome' => self::nome($inicio, $fim), 'data_inicio' => $inicio, 'data_fim' => $fim];
    }

    /** Nome no padrão do sistema: "2026/27" (ou "2027" quando a safra cabe num ano só). */
    public static function nome(string $inicio, string $fim): string
    {
        $a = substr($inicio, 0, 4);
        $b = substr($fim, 0, 4);
        return $a === $b ? $a : $a . '/' . substr($b, 2, 2);
    }

    private static function marcada(): ?array
    {
        return Database::um('SELECT * FROM safras WHERE atual = 1 ORDER BY data_inicio DESC LIMIT 1');
    }

    private static function contem(array $safra, string $dia): bool
    {
        return $safra['data_inicio'] <= $dia && $dia <= $safra['data_fim'];
    }

    /**
     * Cria as safras que faltam até a de $hoje, marca a atual e herda/realoca os dados.
     * Devolve ['safra' => a que vale, 'resumo' => texto da virada ou null se nada mudou,
     * 'realocados' => int, 'herdados' => int].
     */
    private static function virar(string $hoje): array
    {
        $semMudar = fn (?array $safra): array => ['safra' => $safra, 'resumo' => null, 'realocados' => 0, 'herdados' => 0];
        // Trava: duas requisições simultâneas não criam a mesma safra duas vezes.
        if ((int) Database::valor('SELECT GET_LOCK(?, 10)', [self::TRAVA]) !== 1) {
            return $semMudar(self::marcada()); // outra requisição está virando; segue com a marcada
        }
        $pdo = Database::conexao();
        $propria = false;
        try {
            // Dentro da trava, reconfere: outra requisição pode ter virado enquanto esperávamos.
            $marcada = self::marcada();
            if ($marcada !== null && self::contem($marcada, $hoje)) {
                return $semMudar($marcada);
            }
            $todas = Database::todos('SELECT * FROM safras ORDER BY data_inicio, id');
            if (!$todas) {
                return $semMudar(null);
            }
            $propria = !$pdo->inTransaction();
            if ($propria) {
                $pdo->beginTransaction();
            }

            $nova = null;
            foreach ($todas as $s) {
                if (self::contem($s, $hoje)) {
                    $nova = $s; // já existe a safra de hoje: só faltava a marca
                }
            }
            $criadas = [];
            if ($nova === null) {
                $ultima = $todas[0];
                foreach ($todas as $s) {
                    if ($s['data_fim'] > $ultima['data_fim']) {
                        $ultima = $s;
                    }
                }
                // Hoje antes da 1ª safra ou num buraco entre duas: não há o que criar para a frente.
                for ($i = 0; $ultima['data_fim'] < $hoje && $i < self::MAX_POR_VIRADA; $i++) {
                    $p = self::proxima($ultima);
                    Database::executar(
                        'INSERT INTO safras (nome, data_inicio, data_fim, atual) VALUES (?,?,?,0)',
                        [$p['nome'], $p['data_inicio'], $p['data_fim']]
                    );
                    $p['id'] = Database::ultimoId();
                    $p['atual'] = 0;
                    $criadas[] = $p;
                    $todas[] = $p;
                    $ultima = $p;
                }
                if (self::contem($ultima, $hoje)) {
                    $nova = $ultima;
                }
            }
            if ($nova === null) {
                if ($propria) {
                    $pdo->rollBack();
                }
                $propria = false;
                return $semMudar($marcada);
            }

            Database::executar('UPDATE safras SET atual = IF(id = ?, 1, 0)', [(int) $nova['id']]);
            $nova['atual'] = 1;

            // Safras que passaram a valer nesta virada: as que começam depois da que estava marcada.
            $alvos = [];
            foreach ($todas as $s) {
                if ($s['data_inicio'] <= $nova['data_inicio']
                    && ($marcada === null ? (int) $s['id'] === (int) $nova['id'] : $s['data_inicio'] > $marcada['data_inicio'])) {
                    $alvos[] = $s;
                }
            }
            $realocados = 0;
            foreach ($alvos as $s) {
                $realocados += self::realocar($s, $todas);
            }
            $herdados = self::herdarPotencial($nova);

            if ($propria) {
                $pdo->commit();
            }
            $propria = false;

            $resumo = 'safra ' . $nova['nome'] . ' (' . $nova['data_inicio'] . ' a ' . $nova['data_fim'] . ')'
                . ($marcada ? ' · antes: ' . $marcada['nome'] : '')
                . ($criadas ? ' · ' . count($criadas) . ' criada(s)' : '')
                . " · {$realocados} lançamento(s) realocado(s) · potencial herdado: {$herdados}";
            return ['safra' => $nova, 'resumo' => $resumo, 'realocados' => $realocados, 'herdados' => $herdados];
        } catch (\Throwable $e) {
            if ($propria && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            Database::valor('SELECT RELEASE_LOCK(?)', [self::TRAVA]);
        }
    }

    /**
     * Lançamentos datados dentro do período de $safra, mas carimbados com uma safra
     * ANTERIOR (a virada atrasou), passam para $safra. Devolve quantos mudaram.
     */
    private static function realocar(array $safra, array $todas): int
    {
        $anteriores = [];
        foreach ($todas as $s) {
            if ($s['data_inicio'] < $safra['data_inicio']) {
                $anteriores[] = (int) $s['id'];
            }
        }
        if (!$anteriores) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($anteriores), '?'));
        $ini = $safra['data_inicio'];
        $depois = date('Y-m-d', strtotime($safra['data_fim'] . ' +1 day'));
        $n = 0;
        // tabela => coluna de data que diz a qual safra o lançamento pertence
        foreach (['pedidos' => 'criado_em', 'compras' => 'data_compra', 'plantios' => 'data_plantio', 'planos_safra' => 'criado_em'] as $tabela => $coluna) {
            $n += Database::executar(
                "UPDATE {$tabela} SET safra_id = ? WHERE safra_id IN ({$in}) AND {$coluna} >= ? AND {$coluna} < ?",
                array_merge([(int) $safra['id']], $anteriores, [$ini, $depois])
            )->rowCount();
        }
        return $n;
    }

    /**
     * Potencial de compra da safra nova = o da safra anterior mais recente que tiver
     * potencial, para quem ainda não tem (uk_pot: cliente + família + safra).
     */
    private static function herdarPotencial(array $nova): int
    {
        $origem = Database::valor(
            'SELECT s.id FROM safras s
              WHERE s.data_inicio < ? AND EXISTS (SELECT 1 FROM potencial_compra pc WHERE pc.safra_id = s.id)
              ORDER BY s.data_inicio DESC LIMIT 1',
            [$nova['data_inicio']]
        );
        if (!$origem) {
            return 0;
        }
        return Database::executar(
            'INSERT IGNORE INTO potencial_compra (cliente_id, familia_id, safra_id, valor_potencial)
             SELECT cliente_id, familia_id, ?, valor_potencial FROM potencial_compra WHERE safra_id = ?',
            [(int) $nova['id'], (int) $origem]
        )->rowCount();
    }

    /** Avisa os Administradores (sino): a virada muda o que as telas comerciais mostram. */
    private static function avisarAdministradores(array $nova, int $realocados, int $herdados): void
    {
        try {
            $texto = 'Pedidos, potencial, gap de recompra e churn passam a usar a safra nova.'
                . ($herdados > 0 ? ' Potencial copiado da safra anterior.' : '')
                . ($realocados > 0 ? " {$realocados} lançamento(s) passaram para ela." : '')
                . ' Informe o plano de safra dos produtores.';
            foreach (Database::todos("SELECT id FROM usuarios WHERE perfil = 'Administrador' AND ativo = 1") as $u) {
                NotificacaoService::criar((int) $u['id'], 'safra', 'Safra comercial ' . $nova['nome'] . ' iniciada', $texto, 'index.php?r=relatorios/potencial');
            }
        } catch (\Throwable $e) {
            error_log('[CRM] Aviso de virada de safra falhou: ' . $e->getMessage());
        }
    }
}
