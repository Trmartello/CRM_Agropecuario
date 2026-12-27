<?php

namespace App\Services;

use App\Core\Database;

/**
 * Atividades de campo (schema v52): o que foi FEITO no talhão — aplicações, adubações,
 * correção, irrigação — com data, área e os produtos usados (nome + dose). Uma atividade
 * pode ter vários produtos (mistura de tanque).
 *
 * SEM VALORES EM R$ (decisão do dono do produto): o custo individual do produtor é
 * fechado para o campo (firewall de `lavoura_custo`); aqui entram só produto, dose e data.
 *
 * Plantio e colheita NÃO são digitados aqui: já existem em `plantios` e aparecem na
 * mesma linha do tempo só para leitura (evita lançar a mesma coisa duas vezes).
 */
class AtividadeCampoService
{
    /** tipo => rótulo, ícone (bootstrap-icons), família sugerida e se exige produto */
    public const TIPOS = [
        'fungicida'      => ['rotulo' => 'Aplicação de fungicida',  'icone' => 'bi-droplet-half', 'familia' => 'Fungicidas', 'produto' => true, 'unidade' => 'L/ha'],
        'inseticida'     => ['rotulo' => 'Aplicação de inseticida', 'icone' => 'bi-bug', 'familia' => 'Inseticidas', 'produto' => true, 'unidade' => 'L/ha'],
        'herbicida'      => ['rotulo' => 'Aplicação de herbicida',  'icone' => 'bi-flower3', 'familia' => 'Herbicidas', 'produto' => true, 'unidade' => 'L/ha'],
        'biologico'      => ['rotulo' => 'Aplicação de biológico',  'icone' => 'bi-virus', 'familia' => 'Biológicos', 'produto' => true, 'unidade' => 'L/ha'],
        'adubacao_base'  => ['rotulo' => 'Adubação de base',        'icone' => 'bi-moisture', 'familia' => 'Fertilizantes', 'produto' => true, 'unidade' => 'kg/ha'],
        'adubacao_cobertura' => ['rotulo' => 'Adubação de cobertura', 'icone' => 'bi-moisture', 'familia' => 'Fertilizantes', 'produto' => true, 'unidade' => 'kg/ha'],
        'adubacao_foliar' => ['rotulo' => 'Adubação foliar',        'icone' => 'bi-droplet', 'familia' => 'Adubos Foliares / Nutrição', 'produto' => true, 'unidade' => 'L/ha'],
        'correcao'       => ['rotulo' => 'Correção do solo (calcário/gesso)', 'icone' => 'bi-layers', 'familia' => null, 'produto' => true, 'unidade' => 't/ha'],
        'tratamento_sementes' => ['rotulo' => 'Tratamento de sementes', 'icone' => 'bi-capsule', 'familia' => null, 'produto' => true, 'unidade' => 'mL/100 kg'],
        'irrigacao'      => ['rotulo' => 'Irrigação',               'icone' => 'bi-water', 'familia' => null, 'produto' => false, 'unidade' => 'mm'],
        'preparo_solo'   => ['rotulo' => 'Preparo do solo',         'icone' => 'bi-tools', 'familia' => null, 'produto' => false, 'unidade' => ''],
        'outra'          => ['rotulo' => 'Outra atividade',         'icone' => 'bi-three-dots', 'familia' => null, 'produto' => false, 'unidade' => ''],
    ];

    public const UNIDADES = ['L/ha', 'mL/ha', 'kg/ha', 'g/ha', 't/ha', 'sc/ha', 'un/ha', 'mL/100 kg', 'g/100 kg', 'mm'];

    public const MAX_PRODUTOS = 10;
    /** A área aplicada pode passar um pouco da cadastrada (bordadura/sobreposição). */
    public const FOLGA_AREA = 1.1;
    /** Janela do snapshot offline (dias). */
    public const DIAS_SNAPSHOT = 365;

    public static function rotulo(string $tipo): string
    {
        return self::TIPOS[$tipo]['rotulo'] ?? 'Atividade';
    }

    /**
     * Cria (id vazio) ou atualiza uma atividade. O talhão já deve ter sido validado
     * contra a carteira. Idempotente pelo `uuid` gerado no formulário: o mesmo envio
     * repetido (resposta perdida na rede ruim, toque duplo) devolve o registro existente.
     *
     * @throws \InvalidArgumentException quando a validação falha.
     * @return array{id:int, duplicado:bool}
     */
    public static function salvar(array $talhao, array $dados, int $usuarioId): array
    {
        $id = (int) ($dados['id'] ?? 0);
        $uuid = trim((string) ($dados['uuid'] ?? ''));
        $uuid = preg_match('/^[A-Za-z0-9-]{8,36}$/', $uuid) ? $uuid : null;
        if ($id === 0 && $uuid !== null) {
            $ja = (int) Database::valor('SELECT id FROM atividades_campo WHERE uuid = ? AND talhao_id = ?', [$uuid, (int) $talhao['id']]);
            if ($ja > 0) {
                return ['id' => $ja, 'duplicado' => true];
            }
        }

        $tipo = (string) ($dados['tipo'] ?? '');
        if (!isset(self::TIPOS[$tipo])) {
            throw new \InvalidArgumentException('Escolha o tipo da atividade.');
        }
        $data = trim((string) ($dados['data_atividade'] ?? ''));
        $d = \DateTime::createFromFormat('!Y-m-d', $data);
        if (!$d || $d->format('Y-m-d') !== $data) {
            throw new \InvalidArgumentException('Informe a data da atividade.');
        }
        if ($data > date('Y-m-d')) {
            throw new \InvalidArgumentException('A data da atividade não pode ser no futuro.');
        }
        if ($data < date('Y-m-d', strtotime('-5 years'))) {
            throw new \InvalidArgumentException('Confira a data da atividade: ela tem mais de 5 anos.');
        }

        $areaTalhao = (float) $talhao['area_ha'];
        $areaMax = self::areaMaxima($talhao);
        $area = self::decimal($dados['area_ha'] ?? '');
        if ($area === null) {
            $area = $areaTalhao ?: null;
        } elseif ($area <= 0) {
            throw new \InvalidArgumentException('A área deve ser maior que zero.');
        } elseif ($areaMax > 0 && $area > $areaMax) {
            throw new \InvalidArgumentException(
                'A área informada (' . numero($area, 1) . ' ha) é maior que o talhão (' . numero($areaTalhao, 1) . ' ha).'
            );
        }

        $produtos = self::produtosValidos($dados['produtos'] ?? []);
        if (self::TIPOS[$tipo]['produto'] && !$produtos) {
            throw new \InvalidArgumentException('Informe o produto usado.');
        }

        $plantio = self::plantioNaData((int) $talhao['id'], $data);
        $safra = trim((string) ($dados['safra'] ?? ''));
        if (!safra_valida($safra)) {
            $safra = $plantio['safra'] ?? null ?: ($talhao['safra'] ?? null ?: safra_sugerida($data));
        }
        $alvo = mb_substr(trim((string) ($dados['alvo'] ?? '')), 0, 160) ?: null;
        $obs = mb_substr(trim((string) ($dados['observacao'] ?? '')), 0, 1000) ?: null;
        $plantioId = $plantio ? (int) $plantio['id'] : null;

        // Atividade + produtos são tudo-ou-nada (a fila offline já abre a transação)
        $pdo = Database::conexao();
        $minha = !$pdo->inTransaction();
        if ($minha) {
            $pdo->beginTransaction();
        }
        try {
            if ($id > 0) {
                Database::executar(
                    'UPDATE atividades_campo SET plantio_id = ?, safra = ?, tipo = ?, data_atividade = ?, area_ha = ?, alvo = ?, observacao = ?
                      WHERE id = ? AND talhao_id = ?',
                    [$plantioId, $safra, $tipo, $data, $area, $alvo, $obs, $id, (int) $talhao['id']]
                );
                Database::executar('DELETE FROM atividade_produtos WHERE atividade_id = ?', [$id]);
            } else {
                Database::executar(
                    'INSERT INTO atividades_campo (uuid, talhao_id, plantio_id, safra, tipo, data_atividade, area_ha, alvo, observacao, usuario_id)
                     VALUES (?,?,?,?,?,?,?,?,?,?)',
                    [$uuid, (int) $talhao['id'], $plantioId, $safra, $tipo, $data, $area, $alvo, $obs, $usuarioId]
                );
                $id = Database::ultimoId();
            }
            foreach ($produtos as $i => $p) {
                Database::executar(
                    'INSERT INTO atividade_produtos (atividade_id, produto_id, nome, dose, unidade, ordem) VALUES (?,?,?,?,?,?)',
                    [$id, $p['produto_id'], $p['nome'], $p['dose'], $p['unidade'], $i + 1]
                );
            }
            if ($minha) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($minha && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Dois envios simultâneos do mesmo formulário: o UNIQUE do uuid segura o segundo
            if ($minha && $uuid !== null && $e instanceof \PDOException && (string) $e->getCode() === '23000') {
                $ja = (int) Database::valor('SELECT id FROM atividades_campo WHERE uuid = ?', [$uuid]);
                if ($ja > 0) {
                    return ['id' => $ja, 'duplicado' => true];
                }
            }
            throw $e;
        }
        return ['id' => $id, 'duplicado' => false];
    }

    /** Maior área aceita (ha): a do talhão (líquida ou medida, a maior) + folga; 0 = sem área cadastrada. */
    public static function areaMaxima(array $talhao): float
    {
        return round(max((float) $talhao['area_ha'], (float) ($talhao['area_gps'] ?? 0)) * self::FOLGA_AREA, 2);
    }

    /** @return array<int, array{produto_id:?int, nome:string, dose:?float, unidade:?string}> */
    private static function produtosValidos(mixed $linhas): array
    {
        $out = [];
        foreach (is_array($linhas) ? $linhas : [] as $l) {
            if (!is_array($l)) {
                continue;
            }
            $nome = mb_substr(trim((string) ($l['nome'] ?? '')), 0, 160);
            $dose = self::decimal($l['dose'] ?? '');
            if ($nome === '') {
                if ($dose !== null) {
                    throw new \InvalidArgumentException('Há uma dose sem o nome do produto.');
                }
                continue;
            }
            if ($dose !== null && ($dose <= 0 || $dose > 99999)) {
                throw new \InvalidArgumentException('Confira a dose de "' . $nome . '".');
            }
            $unidade = (string) ($l['unidade'] ?? '');
            if ($dose !== null && !in_array($unidade, self::UNIDADES, true)) {
                throw new \InvalidArgumentException('Escolha a unidade da dose de "' . $nome . '".');
            }
            // O nome digitado casa com o catálogo quando é igual; senão fica só o texto
            $produtoId = (int) Database::valor('SELECT id FROM produtos WHERE nome = ? LIMIT 1', [$nome]);
            $out[] = ['produto_id' => $produtoId ?: null, 'nome' => $nome, 'dose' => $dose, 'unidade' => $dose !== null ? $unidade : null];
        }
        if (count($out) > self::MAX_PRODUTOS) {
            throw new \InvalidArgumentException('Máximo de ' . self::MAX_PRODUTOS . ' produtos por atividade.');
        }
        return $out;
    }

    /** "1.234,5" / "0,5" / "0.5" → float; vazio → null. */
    private static function decimal(mixed $v): ?float
    {
        $v = trim((string) (is_scalar($v) ? $v : ''));
        if ($v === '') {
            return null;
        }
        if (str_contains($v, ',')) {
            $v = str_replace(',', '.', str_replace('.', '', $v));
        }
        if (!is_numeric($v)) {
            throw new \InvalidArgumentException('Número inválido: use, por exemplo, 0,5.');
        }
        return round((float) $v, 3);
    }

    /** Plantio que estava no talhão naquela data (ativo, ou colhido depois dela). */
    private static function plantioNaData(int $talhaoId, string $data): ?array
    {
        return Database::um(
            'SELECT id, safra FROM plantios
              WHERE talhao_id = ? AND data_plantio <= ? AND (encerrado = 0 OR colhido_em IS NULL OR colhido_em >= ?)
              ORDER BY data_plantio DESC, id DESC LIMIT 1',
            [$talhaoId, $data, $data]
        ) ?: null;
    }

    /** Atividades de UM talhão, mais recentes primeiro, com plantio/colheita intercalados. */
    public static function doTalhao(int $talhaoId): array
    {
        $lista = self::comProdutos(Database::todos(
            'SELECT a.*, u.nome AS usuario FROM atividades_campo a
               LEFT JOIN usuarios u ON u.id = a.usuario_id
              WHERE a.talhao_id = ? ORDER BY a.data_atividade DESC, a.id DESC',
            [$talhaoId]
        ));
        foreach (Database::todos(
            'SELECT p.*, cu.nome AS cultura FROM plantios p JOIN culturas cu ON cu.id = p.cultura_id WHERE p.talhao_id = ?',
            [$talhaoId]
        ) as $p) {
            array_push($lista, ...self::linhasDoPlantio($p));
        }
        usort($lista, fn ($a, $b) => [$b['data'], $b['id']] <=> [$a['data'], $a['id']]);
        return $lista;
    }

    /** Plantio e colheita como linhas só de leitura da linha do tempo (id 0 = não editável). */
    private static function linhasDoPlantio(array $p): array
    {
        $base = ['id' => 0, 'talhao_id' => (int) $p['talhao_id'], 'safra' => $p['safra'], 'area_ha' => null, 'alvo' => null, 'produtos' => [], 'usuario' => null, 'usuario_id' => null];
        $out = [$base + [
            'tipo' => 'plantio', 'rotulo' => 'Plantio', 'icone' => 'bi-flower1', 'data' => $p['data_plantio'],
            'observacao' => $p['cultura'] . ($p['cultivar'] ? ' · ' . $p['cultivar'] : ''),
        ]];
        if ((int) $p['encerrado'] === 1 && $p['colhido_em']) {
            $out[] = $base + [
                'tipo' => 'colheita', 'rotulo' => 'Colheita', 'icone' => 'bi-basket', 'data' => $p['colhido_em'],
                'observacao' => $p['cultura'] . ($p['produtividade'] !== null ? ' · ' . numero($p['produtividade'], 1) . ' sc/ha' : ''),
            ];
        }
        return $out;
    }

    /** Anexa os produtos numa consulta só e normaliza as linhas para a tela. */
    private static function comProdutos(array $linhas): array
    {
        if (!$linhas) {
            return [];
        }
        $ids = array_map(fn ($l) => (int) $l['id'], $linhas);
        $porAtividade = [];
        foreach (array_chunk($ids, 1000) as $lote) {
            foreach (Database::todos(
                'SELECT * FROM atividade_produtos WHERE atividade_id IN (' . implode(',', array_fill(0, count($lote), '?')) . ') ORDER BY atividade_id, ordem',
                $lote
            ) as $p) {
                $porAtividade[(int) $p['atividade_id']][] = [
                    'nome' => $p['nome'], 'dose' => $p['dose'] !== null ? (float) $p['dose'] : null, 'unidade' => $p['unidade'],
                ];
            }
        }
        return array_map(fn ($l) => [
            'id' => (int) $l['id'], 'talhao_id' => (int) $l['talhao_id'], 'tipo' => $l['tipo'],
            'rotulo' => self::rotulo($l['tipo']), 'icone' => self::TIPOS[$l['tipo']]['icone'] ?? 'bi-three-dots',
            'data' => $l['data_atividade'], 'safra' => $l['safra'],
            'area_ha' => $l['area_ha'] !== null ? (float) $l['area_ha'] : null,
            'alvo' => $l['alvo'], 'observacao' => $l['observacao'],
            'usuario' => $l['usuario'] ?? null, 'usuario_id' => $l['usuario_id'] !== null ? (int) $l['usuario_id'] : null,
            'produtos' => $porAtividade[(int) $l['id']] ?? [],
        ], $linhas);
    }

    /** Texto curto dos produtos: "Fox Xpro 0,5 L/ha + Aureo 0,25 L/ha". */
    public static function textoProdutos(array $produtos): string
    {
        return implode(' + ', array_map(
            fn ($p) => $p['nome'] . ($p['dose'] !== null ? ' ' . self::doseBr($p['dose']) . ' ' . $p['unidade'] : ''),
            $produtos
        ));
    }

    /** 0.5 → "0,5"; 100 → "100"; 0.125 → "0,125" (sem zeros à direita). */
    public static function doseBr(float $dose): string
    {
        return rtrim(rtrim(number_format($dose, 3, ',', '.'), '0'), ',');
    }

    /** talhao_id => ['total' => n, 'ultima' => linha] para a ficha do produtor. */
    public static function resumoPorCliente(int $clienteId): array
    {
        $out = [];
        foreach (Database::todos(
            'SELECT a.talhao_id, a.tipo, a.data_atividade FROM atividades_campo a
               JOIN talhoes t ON t.id = a.talhao_id
               JOIN propriedades pr ON pr.id = t.propriedade_id
              WHERE pr.cliente_id = ? ORDER BY a.data_atividade DESC, a.id DESC',
            [$clienteId]
        ) as $l) {
            $tid = (int) $l['talhao_id'];
            $out[$tid] ??= ['total' => 0, 'ultima' => self::rotulo($l['tipo']), 'data' => $l['data_atividade']];
            $out[$tid]['total']++;
        }
        return $out;
    }

    /** Atividades do produtor na janela da safra (relatório de fechamento). */
    public static function doClienteNoPeriodo(int $clienteId, string $inicio, string $fim): array
    {
        $linhas = Database::todos(
            'SELECT a.*, t.nome AS talhao, pr.nome AS propriedade FROM atividades_campo a
               JOIN talhoes t ON t.id = a.talhao_id
               JOIN propriedades pr ON pr.id = t.propriedade_id
              WHERE pr.cliente_id = ? AND a.data_atividade BETWEEN ? AND ?
              ORDER BY pr.nome, t.nome, a.data_atividade, a.id',
            [$clienteId, $inicio, $fim]
        );
        $out = self::comProdutos($linhas);
        foreach ($out as $i => &$l) {
            $l['talhao'] = $linhas[$i]['talhao'];
            $l['propriedade'] = $linhas[$i]['propriedade'];
        }
        unset($l);
        return $out;
    }

    /** talhao_id => atividades recentes da carteira (snapshot offline). $filtro usa o alias c. */
    public static function daCarteira(string $filtro, array $params): array
    {
        $out = [];
        foreach (self::comProdutos(Database::todos(
            "SELECT a.*, u.nome AS usuario FROM atividades_campo a
               JOIN talhoes t ON t.id = a.talhao_id
               JOIN propriedades pr ON pr.id = t.propriedade_id
               JOIN clientes c ON c.id = pr.cliente_id
               LEFT JOIN usuarios u ON u.id = a.usuario_id
              WHERE c.ativo = 1 AND a.data_atividade >= ? AND {$filtro}
              ORDER BY a.data_atividade DESC, a.id DESC",
            array_merge([date('Y-m-d', strtotime('-' . self::DIAS_SNAPSHOT . ' days'))], $params)
        )) as $l) {
            $out[$l['talhao_id']][] = $l;
        }
        return $out;
    }

    public static function contar(int $talhaoId): int
    {
        return (int) Database::valor('SELECT COUNT(*) FROM atividades_campo WHERE talhao_id = ?', [$talhaoId]);
    }
}
