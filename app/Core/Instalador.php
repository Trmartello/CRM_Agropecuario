<?php

namespace App\Core;

use PDO;

/**
 * Instalação automática do banco: na primeira execução (tabelas ausentes),
 * importa o database.sql — simplifica o deploy no Railway e em novos ambientes.
 */
class Instalador
{
    /** Garante que o schema existe; importa o seed se necessário. */
    public static function garantirSchema(): void
    {
        try {
            Database::valor('SELECT 1 FROM usuarios LIMIT 1');
            self::migracoesLeves();
            return; // banco pronto
        } catch (\PDOException $e) {
            // 42S02 = tabela não existe → primeira execução
            if (!in_array($e->getCode(), ['42S02', '42000'], true)) {
                throw $e;
            }
        }

        $arquivo = dirname(__DIR__, 2) . '/database.sql';
        if (!is_file($arquivo)) {
            throw new \RuntimeException('database.sql não encontrado para instalação automática.');
        }

        $sql = file_get_contents($arquivo);

        // O banco do ambiente (ex.: Railway) pode ter outro nome — remove o
        // CREATE DATABASE/USE e importa no banco da conexão atual.
        $sql = preg_replace('/^\s*CREATE DATABASE.*$/mi', '', $sql);
        $sql = preg_replace('/^\s*USE .*$/mi', '', $sql);

        // Conexão dedicada com multi-statements para importar o script inteiro
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $nome = getenv('DB_NAME') ?: 'crm_agropecuario';
        $usuario = getenv('DB_USER') ?: 'crm';
        $senha = getenv('DB_PASS') ?: 'crm123';

        $pdo = new PDO(
            "mysql:host={$host};port={$port};dbname={$nome};charset=utf8mb4",
            $usuario,
            $senha,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
            ]
        );
        $stmt = $pdo->query($sql);
        // Percorre todos os result sets para o driver concluir cada statement
        while ($stmt->nextRowset()) {
            // nada — apenas consome
        }
        $stmt->closeCursor();
    }

    /** Migrações leves para bancos já instalados (tabelas novas de versões posteriores). */
    private static function migracoesLeves(): void
    {
        Database::executar(
            'CREATE TABLE IF NOT EXISTS configuracoes (
               chave VARCHAR(60) PRIMARY KEY,
               valor MEDIUMTEXT NOT NULL,
               atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
             ) ENGINE=InnoDB'
        );
        Database::executar(
            'CREATE TABLE IF NOT EXISTS sessoes_persistentes (
               id INT AUTO_INCREMENT PRIMARY KEY,
               usuario_id INT NOT NULL,
               token_hash CHAR(64) NOT NULL UNIQUE,
               expira_em DATETIME NOT NULL,
               criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
               FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
             ) ENGINE=InnoDB'
        );
        // Amplia a coluna em bancos criados antes (imagens em base64 exigem MEDIUMTEXT)
        $tipo = Database::valor(
            "SELECT DATA_TYPE FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'configuracoes' AND COLUMN_NAME = 'valor'"
        );
        if ($tipo === 'text') {
            Database::executar('ALTER TABLE configuracoes MODIFY valor MEDIUMTEXT NOT NULL');
        }

        // Migrações versionadas: bancos instalados em fases anteriores ganham
        // as estruturas novas automaticamente, sem recriação manual.
        $versao = (int) (Database::valor("SELECT valor FROM configuracoes WHERE chave = 'schema_versao'") ?: 1);
        if ($versao < 2) {
            self::migrarParaV2();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '2')
                 ON DUPLICATE KEY UPDATE valor = '2'"
            );
        }
        if ($versao < 3) {
            self::migrarParaV3();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '3')
                 ON DUPLICATE KEY UPDATE valor = '3'"
            );
        }
        if ($versao < 4) {
            self::migrarParaV4();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '4')
                 ON DUPLICATE KEY UPDATE valor = '4'"
            );
        }
        if ($versao < 5) {
            self::migrarParaV5();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '5')
                 ON DUPLICATE KEY UPDATE valor = '5'"
            );
        }
        if ($versao < 6) {
            self::migrarParaV6();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '6')
                 ON DUPLICATE KEY UPDATE valor = '6'"
            );
        }
        if ($versao < 7) {
            self::migrarParaV7();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '7')
                 ON DUPLICATE KEY UPDATE valor = '7'"
            );
        }
        if ($versao < 8) {
            self::migrarParaV8();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '8')
                 ON DUPLICATE KEY UPDATE valor = '8'"
            );
        }
        if ($versao < 9) {
            self::migrarParaV9();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '9')
                 ON DUPLICATE KEY UPDATE valor = '9'"
            );
        }
        if ($versao < 10) {
            self::adicionarColuna('agenda_eventos', 'ordem', 'ordem SMALLINT NOT NULL DEFAULT 0 AFTER hora');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '10')
                 ON DUPLICATE KEY UPDATE valor = '10'"
            );
        }
        if ($versao < 11) {
            self::adicionarColuna('clientes', 'linha', 'linha VARCHAR(120) NULL AFTER municipio');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '11')
                 ON DUPLICATE KEY UPDATE valor = '11'"
            );
        }
        if ($versao < 12) {
            self::adicionarColuna('visitas', 'finalizada',
                "finalizada TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = cadastro salvo incompleto' AFTER sincronizada_offline");
            self::adicionarColuna('visitas', 'completude',
                "completude TINYINT NOT NULL DEFAULT 100 COMMENT 'percentual de campos preenchidos' AFTER finalizada");
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '12')
                 ON DUPLICATE KEY UPDATE valor = '12'"
            );
        }
        if ($versao < 13) {
            // Idempotência do offline (O3): dedup de reenvios da fila por uuid.
            if (!self::temTabela('sync_processados')) {
                Database::executar(
                    'CREATE TABLE sync_processados (
                        uuid VARCHAR(36) NOT NULL PRIMARY KEY,
                        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                     ) ENGINE=InnoDB'
                );
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '13')
                 ON DUPLICATE KEY UPDATE valor = '13'"
            );
        }
        if ($versao < 14) {
            // Segurança de produção: troca obrigatória de senha + bloqueio de tentativas
            self::adicionarColuna('usuarios', 'trocar_senha',
                "trocar_senha TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = deve definir nova senha no próximo acesso' AFTER ativo");
            if (!self::temTabela('login_tentativas')) {
                Database::executar(
                    'CREATE TABLE login_tentativas (
                        chave VARCHAR(190) NOT NULL PRIMARY KEY,
                        tentativas INT NOT NULL DEFAULT 0,
                        bloqueado_ate DATETIME NULL,
                        atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                     ) ENGINE=InnoDB'
                );
            }
            // Instalações existentes (ex.: Railway) ainda usam as senhas do seed:
            // obriga todo mundo a definir uma senha própria no próximo acesso.
            Database::executar('UPDATE usuarios SET trocar_senha = 1');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '14')
                 ON DUPLICATE KEY UPDATE valor = '14'"
            );
        }
        if ($versao < 15) {
            // Trilha de auditoria ampliada (a tabela existe desde a Fase 1; ganha perfil e ip)
            self::adicionarColuna('auditoria', 'perfil', 'perfil VARCHAR(30) NULL AFTER usuario_id');
            self::adicionarColuna('auditoria', 'ip', 'ip VARCHAR(45) NULL AFTER dados');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '15')
                 ON DUPLICATE KEY UPDATE valor = '15'"
            );
        }
        if ($versao < 16) {
            // Web Push: assinaturas por aparelho
            if (!self::temTabela('push_assinaturas')) {
                Database::executar(
                    'CREATE TABLE push_assinaturas (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        usuario_id INT NOT NULL,
                        endpoint_hash CHAR(64) NOT NULL UNIQUE,
                        endpoint TEXT NOT NULL,
                        p256dh VARCHAR(255) NULL,
                        auth VARCHAR(64) NULL,
                        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                     ) ENGINE=InnoDB'
                );
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '16')
                 ON DUPLICATE KEY UPDATE valor = '16'"
            );
        }
        if ($versao < 17) {
            // Fase 6C: segmentação da carteira (calculada + override manual do gestor)
            self::adicionarColuna('clientes', 'segmento',
                "segmento CHAR(1) NULL COMMENT 'segmento calculado (A/B/C/D/P) — cache do SegmentacaoService' AFTER prospecto");
            self::adicionarColuna('clientes', 'segmento_manual',
                "segmento_manual CHAR(1) NULL COMMENT 'segmento fixado pelo gestor (prevalece sobre o calculado)' AFTER segmento");
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '17')
                 ON DUPLICATE KEY UPDATE valor = '17'"
            );
        }
        if ($versao < 18) {
            self::migrarParaV18();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '18')
                 ON DUPLICATE KEY UPDATE valor = '18'"
            );
        }
        if ($versao < 19) {
            self::migrarParaV19();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '19')
                 ON DUPLICATE KEY UPDATE valor = '19'"
            );
        }
        if ($versao < 20) {
            self::migrarParaV20();
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '20')
                 ON DUPLICATE KEY UPDATE valor = '20'"
            );
        }
        if ($versao < 21) {
            // Fenologia configurável: foto/arte personalizada por estágio
            // (NULL = ilustração padrão do sistema, gerada em SVG no app)
            self::adicionarColuna('fenologia_estagios', 'imagem',
                'imagem MEDIUMBLOB NULL COMMENT "foto/arte personalizada da fase (NULL = ilustração padrão do sistema)" AFTER caracteristicas');
            self::adicionarColuna('fenologia_estagios', 'imagem_mime',
                'imagem_mime VARCHAR(40) NULL AFTER imagem');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '21')
                 ON DUPLICATE KEY UPDATE valor = '21'"
            );
        }
        if ($versao < 22) {
            // Fase 6A: croqui das propriedades — contorno GPS por talhão
            self::adicionarColuna('talhoes', 'contorno',
                'contorno TEXT NULL COMMENT "croqui: vértices [[lat,lng],...] marcados no campo (Fase 6A)" AFTER cultura_id');
            self::adicionarColuna('talhoes', 'area_gps',
                'area_gps DECIMAL(10,2) NULL COMMENT "área (ha) calculada pelo contorno GPS" AFTER contorno');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '22')
                 ON DUPLICATE KEY UPDATE valor = '22'"
            );
        }
        if ($versao < 23) {
            // Croqui v2: divisa (área total) da PROPRIEDADE, além dos talhões
            self::adicionarColuna('propriedades', 'contorno',
                'contorno TEXT NULL COMMENT "croqui: divisa da propriedade [[lat,lng],...] (Fase 6A)" AFTER longitude');
            self::adicionarColuna('propriedades', 'area_gps',
                'area_gps DECIMAL(10,2) NULL COMMENT "área total (ha) calculada pelo contorno GPS" AFTER contorno');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '23')
                 ON DUPLICATE KEY UPDATE valor = '23'"
            );
        }
        if ($versao < 24) {
            // Visita rápida de campo: Iniciar Visita (duração real) + produtor presente
            self::adicionarColuna('visitas', 'hora_inicio',
                'hora_inicio TIME NULL COMMENT "botão Iniciar Visita (carimba a chegada no campo)" AFTER sincronizada_offline');
            self::adicionarColuna('visitas', 'hora_fim',
                'hora_fim TIME NULL COMMENT "preenchida ao salvar quando a visita foi iniciada — dá a duração real" AFTER hora_inicio');
            self::adicionarColuna('visitas', 'produtor_presente',
                'produtor_presente TINYINT(1) NULL COMMENT "1/0 = produtor estava presente na visita (NULL = não informado)" AFTER hora_fim');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '24')
                 ON DUPLICATE KEY UPDATE valor = '24'"
            );
        }
        if ($versao < 25) {
            // Auditoria de campo (antifraude): GPS do "Iniciar Visita" + verificação
            // do local do lançamento contra a propriedade cadastrada
            self::adicionarColuna('visitas', 'inicio_lat',
                'inicio_lat DECIMAL(10,7) NULL COMMENT "GPS capturado ao tocar em Iniciar Visita" AFTER produtor_presente');
            self::adicionarColuna('visitas', 'inicio_lng',
                'inicio_lng DECIMAL(10,7) NULL AFTER inicio_lat');
            self::adicionarColuna('visitas', 'inicio_precisao',
                'inicio_precisao SMALLINT UNSIGNED NULL COMMENT "precisão do GPS em metros" AFTER inicio_lng');
            self::adicionarColuna('visitas', 'dist_propriedade_m',
                'dist_propriedade_m INT NULL COMMENT "distância (m) do lançamento à propriedade (0 = dentro do croqui)" AFTER inicio_precisao');
            self::adicionarColuna('visitas', 'fora_propriedade',
                'fora_propriedade TINYINT(1) NULL COMMENT "1 = lançada fora da propriedade cadastrada; NULL = sem GPS/referência" AFTER dist_propriedade_m');
            // Comentário individual por foto (visita_fotos.legenda já existia)
            self::adicionarColuna('reclamacao_fotos', 'legenda',
                'legenda VARCHAR(255) NULL AFTER arquivo');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '25')
                 ON DUPLICATE KEY UPDATE valor = '25'"
            );
        }
        if ($versao < 26) {
            // Integração Qlik/ERP: código do vendedor no ERP vincula as cargas do CAP
            self::adicionarColuna('usuarios', 'cod_vendedor',
                'cod_vendedor INT NULL COMMENT "código do vendedor no ERP/CAP (vincula as cargas do Qlik)" AFTER cliente_id');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '26')
                 ON DUPLICATE KEY UPDATE valor = '26'"
            );
        }
        if ($versao < 27) {
            // Carga de clientes do Qlik: código do cliente no ERP (upsert idempotente)
            self::adicionarColuna('clientes', 'cod_erp',
                'cod_erp INT NULL COMMENT "código do cliente no ERP (vincula as cargas do Qlik)" AFTER prospecto');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '27')
                 ON DUPLICATE KEY UPDATE valor = '27'"
            );
        }
        if ($versao < 28) {
            // CAR (SICAR): número de inscrição + divisa oficial importada do shapefile
            self::adicionarColuna('propriedades', 'car_numero',
                'car_numero VARCHAR(60) NULL COMMENT "número de inscrição no CAR (SICAR)" AFTER area_gps');
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '28')
                 ON DUPLICATE KEY UPDATE valor = '28'"
            );
        }
        if ($versao < 29) {
            // Base do CAR por município (identificar imóvel por GPS, offline)
            if (!self::temTabela('car_imoveis')) {
                Database::executar(
                    'CREATE TABLE car_imoveis (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        cod_imovel VARCHAR(80) NOT NULL,
                        municipio VARCHAR(120) NOT NULL,
                        uf CHAR(2) NOT NULL DEFAULT "SC",
                        contorno MEDIUMTEXT NOT NULL,
                        area_ha DECIMAL(10,2) NULL,
                        min_lat DECIMAL(10,7) NOT NULL,
                        min_lng DECIMAL(10,7) NOT NULL,
                        max_lat DECIMAL(10,7) NOT NULL,
                        max_lng DECIMAL(10,7) NOT NULL,
                        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_car_municipio (municipio, uf),
                        INDEX idx_car_bbox (min_lat, max_lat, min_lng, max_lng)
                     ) ENGINE=InnoDB'
                );
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '29')
                 ON DUPLICATE KEY UPDATE valor = '29'"
            );
        }
        if ($versao < 30) {
            // Código IBGE do município no CAR: dedup por município na importação
            // (importar município a município acumula, sem apagar os anteriores).
            // O contorno passa a aceitar multipolygon (imóveis com partes desconexas).
            self::adicionarColuna('car_imoveis', 'cod_ibge',
                "cod_ibge VARCHAR(7) NULL COMMENT 'código IBGE do município (do cod_imovel do SICAR)' AFTER cod_imovel");
            if (self::temTabela('car_imoveis') && !self::temIndice('car_imoveis', 'idx_car_ibge')) {
                Database::executar('ALTER TABLE car_imoveis ADD INDEX idx_car_ibge (cod_ibge)');
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '30')
                 ON DUPLICATE KEY UPDATE valor = '30'"
            );
        }
        if ($versao < 31) {
            // IMPORTANTE: marca a versão ANTES do backfill. O backfill é um EXTRA
            // (renomear imóveis JÁ importados) e NÃO pode bloquear o boot — a versão
            // anterior rodava milhares de UPDATE no boot de CADA requisição e, num
            // município grande, passava do timeout do Railway e NUNCA concluía →
            // schema_versao nunca virava 31 → app inacessível (ERR_CONNECTION_TIMED_OUT).
            // Marcando a versão primeiro, o boot volta a responder na hora; o resto
            // dos nomes é corrigido na REIMPORTAÇÃO do município (que grava cod_ibge
            // + nome oficial de qualquer jeito).
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '31')
                 ON DUPLICATE KEY UPDATE valor = '31'"
            );
            try {
                if (self::temTabela('car_imoveis') && self::temColuna('car_imoveis', 'cod_ibge')) {
                    // Best-effort e LIMITADO (uma leva pequena, roda 1x): nunca trava o boot.
                    $rows = Database::todos(
                        'SELECT id, cod_imovel FROM car_imoveis WHERE cod_ibge IS NULL LIMIT 1000'
                    );
                    foreach ($rows as $r) {
                        $ibge = \App\Services\ShapefileService::ibgeDeCodImovel((string) $r['cod_imovel']);
                        if (!$ibge) {
                            continue;
                        }
                        $nome = \App\Services\MunicipiosSul::nome($ibge);
                        if ($nome !== null) {
                            Database::executar(
                                'UPDATE car_imoveis SET cod_ibge = ?, municipio = ? WHERE id = ?',
                                [$ibge, mb_strtoupper($nome), (int) $r['id']]
                            );
                        } else {
                            Database::executar('UPDATE car_imoveis SET cod_ibge = ? WHERE id = ?', [$ibge, (int) $r['id']]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                // o backfill nunca derruba o boot
            }
        }

        if ($versao < 32) {
            // Mapa Territorial (PR 1): imóvel rural (dim_imovel), vínculo N:M
            // imóvel↔produtor (bridge) e talhão por safra (fato). Geometria como
            // JSON + bbox (mesmo padrão de car_imoveis; consulta espacial em PHP).
            if (!self::temTabela('dim_imovel')) {
                Database::executar(
                    'CREATE TABLE dim_imovel (
                        cod_car VARCHAR(60) NOT NULL PRIMARY KEY,
                        nome_imovel VARCHAR(160) NULL,
                        municipio VARCHAR(120) NOT NULL,
                        cod_ibge VARCHAR(7) NULL,
                        uf CHAR(2) NOT NULL DEFAULT "SC",
                        area_ha DECIMAL(12,4) NOT NULL DEFAULT 0,
                        modulos_fiscais DECIMAL(8,2) NULL,
                        tipo_imovel VARCHAR(30) NULL,
                        situacao_car VARCHAR(30) NULL,
                        contorno MEDIUMTEXT NOT NULL,
                        contorno_simpl MEDIUMTEXT NULL,
                        centro_lat DECIMAL(10,7) NOT NULL,
                        centro_lng DECIMAL(10,7) NOT NULL,
                        min_lat DECIMAL(10,7) NOT NULL,
                        min_lng DECIMAL(10,7) NOT NULL,
                        max_lat DECIMAL(10,7) NOT NULL,
                        max_lng DECIMAL(10,7) NOT NULL,
                        fonte VARCHAR(20) NOT NULL DEFAULT "SICAR",
                        dt_carga DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_dim_imovel_mun (municipio, uf),
                        INDEX idx_dim_imovel_ibge (cod_ibge),
                        INDEX idx_dim_imovel_bbox (min_lat, max_lat, min_lng, max_lng)
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('bridge_imovel_produtor')) {
                Database::executar(
                    'CREATE TABLE bridge_imovel_produtor (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        cod_car VARCHAR(60) NOT NULL,
                        produtor_id INT NOT NULL,
                        papel ENUM("proprietario","posseiro","arrendatario","parceiro") NOT NULL,
                        principal TINYINT(1) NOT NULL DEFAULT 0,
                        origem ENUM("documento","gps_visita","informado","manual") NOT NULL,
                        confianca ENUM("alta","media","baixa") NOT NULL,
                        dt_vinculo DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        usuario_id INT NULL,
                        UNIQUE KEY uk_car_prod (cod_car, produtor_id),
                        INDEX idx_bip_prod (produtor_id),
                        FOREIGN KEY (cod_car) REFERENCES dim_imovel(cod_car) ON DELETE CASCADE,
                        FOREIGN KEY (produtor_id) REFERENCES clientes(id) ON DELETE CASCADE,
                        FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('fato_talhao_safra')) {
                Database::executar(
                    'CREATE TABLE fato_talhao_safra (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        cod_car VARCHAR(60) NOT NULL,
                        safra VARCHAR(9) NOT NULL,
                        nome_talhao VARCHAR(120) NOT NULL,
                        cultura VARCHAR(40) NOT NULL,
                        area_plantada DECIMAL(10,3) NOT NULL,
                        produtividade DECIMAL(10,3) NULL,
                        contorno MEDIUMTEXT NULL,
                        fonte VARCHAR(20) NOT NULL DEFAULT "manual",
                        UNIQUE KEY uk_talhao_safra (cod_car, safra, nome_talhao),
                        INDEX idx_fts_cod_car (cod_car),
                        FOREIGN KEY (cod_car) REFERENCES dim_imovel(cod_car) ON DELETE CASCADE
                     ) ENGINE=InnoDB'
                );
            }
            // Seed de demonstração (só se vazio): 5 imóveis fictícios em Concórdia/SC.
            // A bridge NÃO é semeada aqui (depende de clientes que podem não existir
            // no banco já em uso) — o vínculo demo fica só no database.sql (dev).
            if (self::temTabela('dim_imovel') && (int) Database::valor('SELECT COUNT(*) FROM dim_imovel') === 0) {
                Database::executar(
                    'INSERT INTO dim_imovel (cod_car, nome_imovel, municipio, cod_ibge, uf, area_ha, tipo_imovel, situacao_car, contorno, centro_lat, centro_lng, min_lat, min_lng, max_lat, max_lng, fonte) VALUES
                     ("SC-4204202-DEMO0000000000000000000000000001","Sítio Boa Vista","Concórdia","4204202","SC",48.00,"IRU","AT","[[-27.2000,-52.0100],[-27.2000,-52.0030],[-27.2070,-52.0030],[-27.2070,-52.0100]]",-27.2035,-52.0065,-27.2070,-52.0100,-27.2000,-52.0030,"SEED"),
                     ("SC-4204202-DEMO0000000000000000000000000002","Estância Três Pinheiros","Concórdia","4204202","SC",112.00,"IRU","AT","[[-27.2000,-52.0030],[-27.2000,-51.9940],[-27.2100,-51.9940],[-27.2100,-52.0030]]",-27.2050,-51.9985,-27.2100,-52.0030,-27.2000,-51.9940,"SEED"),
                     ("SC-4204202-DEMO0000000000000000000000000003","Sítio Santa Rita","Concórdia","4204202","SC",34.00,"IRU","PE","[[-27.2070,-52.0100],[-27.2070,-52.0030],[-27.2130,-52.0030],[-27.2130,-52.0100]]",-27.2100,-52.0065,-27.2130,-52.0100,-27.2070,-52.0030,"SEED"),
                     ("SC-4204202-DEMO0000000000000000000000000004","Fazenda Rio do Peixe","Concórdia","4204202","SC",186.00,"IRU","AT","[[-27.2100,-52.0030],[-27.2100,-51.9900],[-27.2240,-51.9900],[-27.2240,-52.0030]]",-27.2170,-51.9965,-27.2240,-52.0030,-27.2100,-51.9900,"SEED"),
                     ("SC-4204202-DEMO0000000000000000000000000005","Sítio São Roque","Concórdia","4204202","SC",27.00,"IRU","AT","[[-27.2130,-52.0100],[-27.2130,-52.0040],[-27.2190,-52.0040],[-27.2190,-52.0100]]",-27.2160,-52.0070,-27.2190,-52.0100,-27.2130,-52.0040,"SEED")'
                );
            }
            if (self::temTabela('fato_talhao_safra') && (int) Database::valor('SELECT COUNT(*) FROM fato_talhao_safra') === 0) {
                Database::executar(
                    'INSERT INTO fato_talhao_safra (cod_car, safra, nome_talhao, cultura, area_plantada, fonte) VALUES
                     ("SC-4204202-DEMO0000000000000000000000000001","2025/26","T1 Sede","Milho",22.000,"seed"),
                     ("SC-4204202-DEMO0000000000000000000000000001","2025/26","T2 Baixada","Soja",17.000,"seed"),
                     ("SC-4204202-DEMO0000000000000000000000000004","2025/26","Q1","Soja",72.000,"seed")'
                );
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '32')
                 ON DUPLICATE KEY UPDATE valor = '32'"
            );
        }

        if ($versao < 33) {
            // Mapa Territorial (PR 9): cache do score vindo do Qlik (SCORE_QLIK).
            // O Qlik calcula, o CRM só exibe — os 4 números entram verbatim aqui.
            if (!self::temTabela('cache_score_imovel')) {
                Database::executar(
                    'CREATE TABLE cache_score_imovel (
                        cod_car VARCHAR(60) NOT NULL,
                        safra VARCHAR(9) NOT NULL,
                        potencial DECIMAL(14,2) NOT NULL DEFAULT 0,
                        realizado DECIMAL(14,2) NOT NULL DEFAULT 0,
                        share DECIMAL(6,4) NOT NULL DEFAULT 0,
                        gap DECIMAL(14,2) NOT NULL DEFAULT 0,
                        status_comercial ENUM("ativo","inativo","prospect") NULL,
                        dt_atualizacao DATETIME NOT NULL,
                        PRIMARY KEY (cod_car, safra),
                        INDEX idx_csi_safra (safra)
                     ) ENGINE=InnoDB'
                );
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '33')
                 ON DUPLICATE KEY UPDATE valor = '33'"
            );
        }

        if ($versao < 34) {
            // Custo da Lavoura (spec docs/specs/custo-lavoura.md) — PR 1: migrations.
            // lavoura_custo e lavoura_cenario são SOB FIREWALL (invariante 5): no
            // ambiente real aplicar tools/firewall_custo.sql (o usuário comercial não
            // pode ter SELECT nelas; a app lê por Database::conexaoCusto()). Tipos INT,
            // FKs p/ clientes/talhoes/dim_imovel para casar com o schema do repo.
            if (!self::temTabela('cat_item_custo')) {
                Database::executar(
                    'CREATE TABLE cat_item_custo (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        codigo VARCHAR(30) NOT NULL UNIQUE,
                        descricao VARCHAR(120) NOT NULL,
                        grupo ENUM("coe","cot","ct") NOT NULL,
                        ordem SMALLINT NOT NULL DEFAULT 0,
                        ativo TINYINT(1) NOT NULL DEFAULT 1
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('lavoura_safra')) {
                Database::executar(
                    'CREATE TABLE lavoura_safra (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        produtor_id INT NOT NULL,
                        cod_car VARCHAR(60) NULL,
                        talhao_id INT NULL,
                        safra VARCHAR(9) NOT NULL,
                        cultura VARCHAR(40) NOT NULL,
                        area_ha DECIMAL(10,3) NOT NULL,
                        produtividade_esperada DECIMAL(10,3) NOT NULL,
                        preco_referencia DECIMAL(10,2) NOT NULL,
                        base_custo_padrao ENUM("coe","cot","ct") NOT NULL DEFAULT "ct",
                        dt_criacao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        dt_atualizacao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX ix_prod_safra (produtor_id, safra),
                        FOREIGN KEY (produtor_id) REFERENCES clientes(id) ON DELETE CASCADE,
                        FOREIGN KEY (cod_car) REFERENCES dim_imovel(cod_car),
                        FOREIGN KEY (talhao_id) REFERENCES talhoes(id)
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('lavoura_custo')) {
                Database::executar(
                    'CREATE TABLE lavoura_custo (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        lavoura_safra_id INT NOT NULL,
                        cat_item_id INT NOT NULL,
                        valor_ha DECIMAL(12,2) NOT NULL,
                        fonte ENUM("manual","preset","nf_coperdia") NOT NULL DEFAULT "manual",
                        UNIQUE KEY uk_lc (lavoura_safra_id, cat_item_id),
                        FOREIGN KEY (lavoura_safra_id) REFERENCES lavoura_safra(id) ON DELETE CASCADE,
                        FOREIGN KEY (cat_item_id) REFERENCES cat_item_custo(id)
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('lavoura_cenario')) {
                Database::executar(
                    'CREATE TABLE lavoura_cenario (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        lavoura_safra_id INT NOT NULL,
                        nome VARCHAR(80) NOT NULL,
                        pct_travado DECIMAL(5,4) NOT NULL,
                        preco_travado DECIMAL(10,2) NOT NULL,
                        base_custo ENUM("coe","cot","ct") NOT NULL,
                        versao_motor VARCHAR(12) NOT NULL,
                        resultado_json JSON NOT NULL,
                        dt_criacao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (lavoura_safra_id) REFERENCES lavoura_safra(id) ON DELETE CASCADE
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('ref_mercado')) {
                Database::executar(
                    'CREATE TABLE ref_mercado (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        cultura VARCHAR(40) NOT NULL,
                        fonte ENUM("cepea","b3","coperdia") NOT NULL,
                        vencimento VARCHAR(20) NULL,
                        preco DECIMAL(10,2) NOT NULL,
                        dt_cotacao DATE NOT NULL,
                        UNIQUE KEY uk_ref (cultura, fonte, vencimento, dt_cotacao)
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('agg_custo_regional')) {
                Database::executar(
                    'CREATE TABLE agg_custo_regional (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        safra VARCHAR(9) NOT NULL,
                        cultura VARCHAR(40) NOT NULL,
                        municipio VARCHAR(80) NOT NULL,
                        faixa_area ENUM("ate_20","20_50","50_100","acima_100") NOT NULL,
                        cat_item_id INT NOT NULL,
                        valor_mediano DECIMAL(12,2) NOT NULL,
                        qtd_produtores SMALLINT NOT NULL,
                        dt_calculo DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (cat_item_id) REFERENCES cat_item_custo(id)
                     ) ENGINE=InnoDB'
                );
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '34')
                 ON DUPLICATE KEY UPDATE valor = '34'"
            );
        }

        if ($versao < 35) {
            // Custo da Lavoura PR3: presets por cultura + seed do catálogo CONAB.
            // Somas dos presets reproduzem os golden tests da spec §4
            // (Soja COE=5040/COT=6180/CT=7360; Milho COE=6090/COT=7330/CT=8550).
            if (!self::temTabela('custo_preset')) {
                Database::executar(
                    'CREATE TABLE custo_preset (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        cultura VARCHAR(40) NOT NULL,
                        cat_item_id INT NOT NULL,
                        valor_ha DECIMAL(12,2) NOT NULL,
                        UNIQUE KEY uk_preset (cultura, cat_item_id),
                        FOREIGN KEY (cat_item_id) REFERENCES cat_item_custo(id) ON DELETE CASCADE
                     ) ENGINE=InnoDB'
                );
            }
            // Seed do catálogo só se vazio (não sobrescreve itens já personalizados)
            if ((int) Database::valor('SELECT COUNT(*) FROM cat_item_custo') === 0) {
                $itens = [
                    ['SEMENTES', 'Sementes', 'coe', 1],
                    ['FERTILIZANTES', 'Fertilizantes', 'coe', 2],
                    ['DEFENSIVOS', 'Defensivos (fungicida, inseticida, herbicida)', 'coe', 3],
                    ['CORRETIVOS', 'Corretivos (calcário, gesso)', 'coe', 4],
                    ['OPERACOES', 'Operações mecanizadas (plantio, tratos, colheita)', 'coe', 5],
                    ['MAO_OBRA', 'Mão de obra contratada', 'coe', 6],
                    ['SECAGEM_FRETE', 'Secagem e frete', 'coe', 7],
                    ['SEGURO', 'Seguro da lavoura', 'coe', 8],
                    ['JUROS_CUSTEIO', 'Juros de custeio', 'coe', 9],
                    ['DEPRECIACAO', 'Depreciação de máquinas e benfeitorias', 'cot', 10],
                    ['MAO_OBRA_FAMILIAR', 'Mão de obra familiar (pró-labore)', 'cot', 11],
                    ['MANUTENCAO', 'Manutenção periódica', 'cot', 12],
                    ['OPORTUNIDADE_TERRA', 'Custo de oportunidade da terra (arrendamento)', 'ct', 13],
                    ['OPORTUNIDADE_CAPITAL', 'Custo de oportunidade do capital próprio', 'ct', 14],
                ];
                foreach ($itens as $i) {
                    Database::executar(
                        'INSERT INTO cat_item_custo (codigo, descricao, grupo, ordem) VALUES (?,?,?,?)', $i
                    );
                }
            }
            // Seed dos presets só se vazio, resolvendo o item pelo CÓDIGO (robusto a
            // ids diferentes em bancos que já tinham catálogo próprio)
            if ((int) Database::valor('SELECT COUNT(*) FROM custo_preset') === 0) {
                $presets = [
                    'Soja' => [
                        'SEMENTES' => 480, 'FERTILIZANTES' => 1350, 'DEFENSIVOS' => 1520,
                        'CORRETIVOS' => 190, 'OPERACOES' => 780, 'MAO_OBRA' => 180,
                        'SECAGEM_FRETE' => 260, 'SEGURO' => 130, 'JUROS_CUSTEIO' => 150,
                        'DEPRECIACAO' => 640, 'MAO_OBRA_FAMILIAR' => 260, 'MANUTENCAO' => 240,
                        'OPORTUNIDADE_TERRA' => 900, 'OPORTUNIDADE_CAPITAL' => 280,
                    ],
                    'Milho' => [
                        'SEMENTES' => 900, 'FERTILIZANTES' => 2100, 'DEFENSIVOS' => 980,
                        'CORRETIVOS' => 200, 'OPERACOES' => 890, 'MAO_OBRA' => 190,
                        'SECAGEM_FRETE' => 480, 'SEGURO' => 160, 'JUROS_CUSTEIO' => 190,
                        'DEPRECIACAO' => 700, 'MAO_OBRA_FAMILIAR' => 280, 'MANUTENCAO' => 260,
                        'OPORTUNIDADE_TERRA' => 920, 'OPORTUNIDADE_CAPITAL' => 300,
                    ],
                ];
                foreach ($presets as $cultura => $porCodigo) {
                    foreach ($porCodigo as $codigo => $valor) {
                        Database::executar(
                            'INSERT INTO custo_preset (cultura, cat_item_id, valor_ha)
                             SELECT ?, id, ? FROM cat_item_custo WHERE codigo = ?',
                            [$cultura, $valor, $codigo]
                        );
                    }
                }
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '35')
                 ON DUPLICATE KEY UPDATE valor = '35'"
            );
        }

        if ($versao < 36) {
            // Ingestão de NF do produtor (spec nf-ingestao PR1). As 4 tabelas com
            // dado de produtor são SOB FIREWALL (tools/firewall_custo.sql);
            // map_ncm_item é catálogo genérico. O firewall existe ANTES de
            // qualquer dado de NF entrar (§13).
            if (!self::temTabela('produtor_autorizacao_fiscal')) {
                Database::executar(
                    'CREATE TABLE produtor_autorizacao_fiscal (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        produtor_id INT NOT NULL,
                        provedor VARCHAR(30) NOT NULL,
                        status ENUM("pendente","ativa","revogada","expirada","erro") NOT NULL DEFAULT "pendente",
                        procuracao_ref VARCHAR(120) NULL,
                        dt_autorizacao DATETIME NULL,
                        dt_revogacao DATETIME NULL,
                        dt_atualizacao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        UNIQUE KEY uk_prod_prov (produtor_id, provedor),
                        INDEX ix_paf_status (status),
                        FOREIGN KEY (produtor_id) REFERENCES clientes(id) ON DELETE CASCADE
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('nfe_documento')) {
                Database::executar(
                    'CREATE TABLE nfe_documento (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        chave_acesso CHAR(44) NOT NULL,
                        produtor_id INT NOT NULL,
                        emit_cnpj VARCHAR(14) NULL,
                        emit_nome VARCHAR(160) NULL,
                        serie VARCHAR(6) NULL,
                        numero VARCHAR(20) NULL,
                        dt_emissao DATETIME NULL,
                        valor_total DECIMAL(14,2) NULL,
                        natureza_op VARCHAR(120) NULL,
                        fonte ENUM("dfe","upload","ocr") NOT NULL DEFAULT "dfe",
                        situacao ENUM("capturada","autorizada","cancelada","denegada") NOT NULL DEFAULT "capturada",
                        xml MEDIUMBLOB NULL,
                        dt_captura DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY uk_chave (chave_acesso),
                        INDEX ix_nfe_prod (produtor_id, dt_emissao),
                        FOREIGN KEY (produtor_id) REFERENCES clientes(id) ON DELETE CASCADE
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('nfe_item')) {
                Database::executar(
                    'CREATE TABLE nfe_item (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        nfe_id INT NOT NULL,
                        n_item SMALLINT NOT NULL,
                        descricao VARCHAR(200) NOT NULL,
                        ncm CHAR(8) NULL,
                        cfop CHAR(4) NULL,
                        unidade VARCHAR(10) NULL,
                        quantidade DECIMAL(14,4) NULL,
                        valor_unit DECIMAL(14,6) NULL,
                        valor_total DECIMAL(14,2) NULL,
                        cat_item_id INT NULL,
                        status_map ENUM("sugerido","confirmado","ignorado") NOT NULL DEFAULT "sugerido",
                        FOREIGN KEY (nfe_id) REFERENCES nfe_documento(id) ON DELETE CASCADE,
                        FOREIGN KEY (cat_item_id) REFERENCES cat_item_custo(id),
                        INDEX ix_nfe_item_ncm (ncm)
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('map_ncm_item')) {
                Database::executar(
                    'CREATE TABLE map_ncm_item (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        ncm_prefix VARCHAR(8) NOT NULL,
                        cat_item_id INT NOT NULL,
                        confianca ENUM("alta","media","baixa") NOT NULL DEFAULT "media",
                        UNIQUE KEY uk_ncm (ncm_prefix),
                        FOREIGN KEY (cat_item_id) REFERENCES cat_item_custo(id) ON DELETE CASCADE
                     ) ENGINE=InnoDB'
                );
            }
            if (!self::temTabela('nfe_captura_log')) {
                Database::executar(
                    'CREATE TABLE nfe_captura_log (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        produtor_id INT NULL,
                        provedor VARCHAR(30) NOT NULL,
                        dt_exec DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        documentos INT NOT NULL DEFAULT 0,
                        novos INT NOT NULL DEFAULT 0,
                        status ENUM("ok","erro","sem_autorizacao") NOT NULL,
                        mensagem VARCHAR(255) NULL,
                        FOREIGN KEY (produtor_id) REFERENCES clientes(id) ON DELETE SET NULL
                     ) ENGINE=InnoDB'
                );
            }
            // lavoura_custo.fonte ganha 'dfe' e 'upload' (nf-ingestao §5) — MODIFY
            // idempotente: repete a definição completa do ENUM
            Database::executar(
                'ALTER TABLE lavoura_custo MODIFY fonte
                 ENUM("manual","preset","nf_coperdia","dfe","upload") NOT NULL DEFAULT "manual"'
            );
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '36')
                 ON DUPLICATE KEY UPDATE valor = '36'"
            );
        }

        if ($versao < 37) {
            // NF PR5: seed da heurística NCM -> item de custo (só se vazio; itens
            // resolvidos por CÓDIGO — robusto a catálogos com ids diferentes).
            if ((int) Database::valor('SELECT COUNT(*) FROM map_ncm_item') === 0) {
                $mapa = [
                    ['3101', 'FERTILIZANTES', 'alta'], ['3102', 'FERTILIZANTES', 'alta'],
                    ['3103', 'FERTILIZANTES', 'alta'], ['3104', 'FERTILIZANTES', 'alta'],
                    ['3105', 'FERTILIZANTES', 'alta'],
                    ['3808', 'DEFENSIVOS', 'alta'],
                    ['1209', 'SEMENTES', 'alta'], ['1201', 'SEMENTES', 'media'], ['1005', 'SEMENTES', 'media'],
                    ['2521', 'CORRETIVOS', 'alta'], ['2520', 'CORRETIVOS', 'media'],
                    ['2710', 'OPERACOES', 'media'],
                ];
                foreach ($mapa as [$ncm, $codigo, $conf]) {
                    Database::executar(
                        'INSERT INTO map_ncm_item (ncm_prefix, cat_item_id, confianca)
                         SELECT ?, id, ? FROM cat_item_custo WHERE codigo = ?',
                        [$ncm, $conf, $codigo]
                    );
                }
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '37')
                 ON DUPLICATE KEY UPDATE valor = '37'"
            );
        }

        if ($versao < 38) {
            // Dados de DEMONSTRAÇÃO do módulo de custo/NF para o piloto testar sem
            // digitar tudo à mão. Só popula se ainda NÃO houver lavoura de custo
            // (não toca dados reais do piloto). Envolto em try/catch: se falhar
            // (ex.: firewall já aplicado e credencial de custo sem GRANT), a
            // versão ainda avança e o boot não quebra.
            try {
                self::seedDemoCustoNf();
            } catch (\Throwable $e) {
                error_log('[CRM] seed demo custo/NF ignorado: ' . $e->getMessage());
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '38')
                 ON DUPLICATE KEY UPDATE valor = '38'"
            );
        }

        if ($versao < 39) {
            // Vínculo do usuário Produtor seed ao cadastro de cliente: o UPDATE do
            // database.sql (Fase 4) só roda em instalação nova — bancos migrados
            // (Railway) ficaram com cliente_id NULL e o Portal mostrava "usuário
            // não vinculado". Backfill APENAS do usuário seed ainda sem vínculo,
            // apontando para um produtor que exista (preferindo quem tem lavoura
            // de custo demo, para o Portal abrir com dados).
            try {
                $alvo = null;
                if (self::temTabela('lavoura_safra')) {
                    $alvo = Database::conexaoCusto()->query(
                        'SELECT ls.produtor_id FROM lavoura_safra ls
                          JOIN clientes c ON c.id = ls.produtor_id
                         ORDER BY ls.produtor_id LIMIT 1'
                    )->fetchColumn();
                }
                if (!$alvo) {
                    $alvo = Database::valor('SELECT id FROM clientes WHERE ativo = 1 ORDER BY id LIMIT 1');
                }
                if ($alvo) {
                    Database::executar(
                        "UPDATE usuarios u SET u.cliente_id = ?
                          WHERE u.email = 'produtor@coperdia.com.br' AND u.perfil = 'Produtor'
                            AND (u.cliente_id IS NULL
                                 OR NOT EXISTS (SELECT 1 FROM clientes c WHERE c.id = u.cliente_id))",
                        [(int) $alvo]
                    );
                }
            } catch (\Throwable $e) {
                error_log('[CRM] vínculo do produtor seed ignorado: ' . $e->getMessage());
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '39')
                 ON DUPLICATE KEY UPDATE valor = '39'"
            );
        }
        if ($versao < 40) {
            // Propriedade → IMÓVEIS (CAR) → área de plantio → talhões por cultura e
            // FINALIDADE (docs/specs/propriedade-imoveis-plantio.md). Uma propriedade
            // pode ter vários CARs; cada imóvel tem a própria divisa, a própria área
            // de plantio e os próprios talhões. propriedades.car_numero/contorno/
            // area_gps viram legado: copiados para o 1º imóvel e não mais gravados.
            Database::executar(
                'CREATE TABLE IF NOT EXISTS imoveis (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   propriedade_id INT NOT NULL,
                   nome VARCHAR(120) NULL,
                   car_numero VARCHAR(60) NULL,
                   municipio VARCHAR(120) NULL,
                   area_ha DECIMAL(10,2) NOT NULL DEFAULT 0,
                   contorno TEXT NULL,
                   area_gps DECIMAL(10,2) NULL,
                   area_plantio_ha DECIMAL(10,2) NOT NULL DEFAULT 0,
                   contorno_plantio TEXT NULL,
                   area_plantio_gps DECIMAL(10,2) NULL,
                   ordem INT NOT NULL DEFAULT 0,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   INDEX idx_imoveis_prop (propriedade_id),
                   FOREIGN KEY (propriedade_id) REFERENCES propriedades(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
            Database::executar(
                'CREATE TABLE IF NOT EXISTS finalidades (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   nome VARCHAR(60) NOT NULL UNIQUE,
                   ativo TINYINT(1) NOT NULL DEFAULT 1,
                   ordem INT NOT NULL DEFAULT 0
                 ) ENGINE=InnoDB'
            );
            if ((int) Database::valor('SELECT COUNT(*) FROM finalidades') === 0) {
                Database::executar(
                    "INSERT INTO finalidades (nome, ordem) VALUES
                     ('Grão', 1), ('Silagem', 2), ('Pastagem', 3), ('Feno/Pré-secado', 4), ('Semente', 5)"
                );
            }
            self::adicionarColuna('talhoes', 'imovel_id', 'imovel_id INT NULL AFTER propriedade_id');
            self::adicionarColuna('talhoes', 'finalidade_id', 'finalidade_id INT NULL AFTER cultura_id');
            self::adicionarColuna('plantios', 'finalidade_id', 'finalidade_id INT NULL AFTER cultura_id');
            foreach ([
                ['talhoes', 'fk_talhoes_imovel', 'FOREIGN KEY (imovel_id) REFERENCES imoveis(id) ON DELETE SET NULL'],
                ['talhoes', 'fk_talhoes_finalidade', 'FOREIGN KEY (finalidade_id) REFERENCES finalidades(id) ON DELETE SET NULL'],
                ['plantios', 'fk_plantios_finalidade', 'FOREIGN KEY (finalidade_id) REFERENCES finalidades(id) ON DELETE SET NULL'],
            ] as [$tabela, $nomeFk, $ddl]) {
                $existe = Database::valor(
                    'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
                    [$tabela, $nomeFk]
                );
                if (!$existe) {
                    Database::executar("ALTER TABLE {$tabela} ADD CONSTRAINT {$nomeFk} {$ddl}");
                }
            }
            // Backfill: 1 imóvel por propriedade que ainda não tem, herdando o legado
            Database::executar(
                'INSERT INTO imoveis (propriedade_id, car_numero, municipio, area_ha, contorno, area_gps)
                 SELECT p.id, p.car_numero, p.municipio, p.area_ha, p.contorno, p.area_gps
                   FROM propriedades p
                  WHERE NOT EXISTS (SELECT 1 FROM imoveis i WHERE i.propriedade_id = p.id)'
            );
            // Talhões sem imóvel recebem o PRIMEIRO imóvel da própria propriedade
            Database::executar(
                'UPDATE talhoes t
                   JOIN imoveis i ON i.propriedade_id = t.propriedade_id
                    AND i.id = (SELECT MIN(i2.id) FROM imoveis i2 WHERE i2.propriedade_id = t.propriedade_id)
                    SET t.imovel_id = i.id
                  WHERE t.imovel_id IS NULL'
            );
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '40')
                 ON DUPLICATE KEY UPDATE valor = '40'"
            );
        }
        if ($versao < 41) {
            // Município do imóvel vem da LISTA pré-cadastrada (código IBGE de MunicipiosSul)
            // e é preenchido sozinho pelo nº do CAR ("UF-IBGE-hash"). Backfill: primeiro
            // pelo nº do CAR já gravado, depois pelo nome digitado (sem acento/caixa).
            self::adicionarColuna('imoveis', 'cod_ibge', "cod_ibge CHAR(7) NULL COMMENT 'código IBGE do município (MunicipiosSul)'");
            self::adicionarColuna('imoveis', 'uf', 'uf CHAR(2) NULL');
            $rows = Database::todos("SELECT id, car_numero, municipio FROM imoveis WHERE cod_ibge IS NULL OR cod_ibge = ''");
            foreach ($rows as $r) {
                $m = \App\Services\MunicipiosSul::deCodImovel($r['car_numero'] ?? null);
                if ($m === null && !empty($r['municipio'])) {
                    $m = \App\Services\MunicipiosSul::porCodigo(\App\Services\MunicipiosSul::codigoPorNome($r['municipio']));
                }
                if ($m !== null) {
                    Database::executar('UPDATE imoveis SET cod_ibge = ?, uf = ?, municipio = ? WHERE id = ?',
                        [$m['ibge'], $m['uf'], $m['nome'], (int) $r['id']]);
                }
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '41')
                 ON DUPLICATE KEY UPDATE valor = '41'"
            );
        }
        if ($versao < 42) {
            // Área total da propriedade = SOMA dos CARs (imóveis). Backfill onde já há
            // imóvel com área; propriedade sem CAR mantém a área que tinha.
            $ids = Database::todos('SELECT id FROM propriedades');
            foreach ($ids as $r) {
                \App\Services\AreaPlantioService::sincronizarPropriedade((int) $r['id']);
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '42')
                 ON DUPLICATE KEY UPDATE valor = '42'"
            );
        }
        if ($versao < 43) {
            // Teste de campo: toques repetidos em "Salvar" gravaram o mesmo talhão várias
            // vezes (mesma propriedade/imóvel, mesmo nome, mesmo desenho e área). Remove
            // as cópias — fica a mais antiga — SÓ quando a cópia não tem histórico
            // (visita, lavoura de custo ou plantio apontando para ela).
            try {
                self::removerTalhoesDuplicados();
            } catch (\Throwable $e) {
                error_log('[CRM][migracao v43] limpeza de talhões duplicados falhou: ' . $e->getMessage());
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '43')
                 ON DUPLICATE KEY UPDATE valor = '43'"
            );
        }
        if ($versao < 44) {
            // VÁRIAS áreas de plantio por imóvel (pedido do teste de campo): tabela própria.
            // A área de plantio única (imoveis.contorno_plantio) vira a 1ª linha e a coluna
            // legada é zerada (não conta duas vezes). Idempotente: só converte imóvel sem linha.
            Database::executar(
                'CREATE TABLE IF NOT EXISTS areas_plantio (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   imovel_id INT NOT NULL,
                   nome VARCHAR(120) NOT NULL DEFAULT \'Área de plantio\',
                   contorno TEXT NOT NULL,
                   area_gps DECIMAL(10,2) NOT NULL DEFAULT 0,
                   ordem INT NOT NULL DEFAULT 0,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   INDEX idx_areas_plantio_imovel (imovel_id),
                   FOREIGN KEY (imovel_id) REFERENCES imoveis(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
            $legados = Database::todos(
                'SELECT i.id, i.contorno_plantio, i.area_plantio_gps FROM imoveis i
                  WHERE i.contorno_plantio IS NOT NULL AND i.contorno_plantio <> \'\'
                    AND NOT EXISTS (SELECT 1 FROM areas_plantio a WHERE a.imovel_id = i.id)'
            );
            foreach ($legados as $l) {
                $pts = json_decode((string) $l['contorno_plantio'], true);
                if (!is_array($pts) || count($pts) < 3) {
                    continue;
                }
                $area = $l['area_plantio_gps'] !== null && (float) $l['area_plantio_gps'] > 0
                    ? (float) $l['area_plantio_gps']
                    : \App\Services\CroquiService::areaHa($pts);
                Database::executar(
                    'INSERT INTO areas_plantio (imovel_id, nome, contorno, area_gps, ordem) VALUES (?, ?, ?, ?, 1)',
                    [(int) $l['id'], 'Área de plantio', json_encode($pts), round($area, 2)]
                );
                Database::executar('UPDATE imoveis SET contorno_plantio = NULL, area_plantio_gps = NULL WHERE id = ?', [(int) $l['id']]);
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '44')
                 ON DUPLICATE KEY UPDATE valor = '44'"
            );
        }
        if ($versao < 45) {
            // Fluxo guiado (Divisa → Áreas de plantio → Talhões): o talhão pertence a UMA
            // área de plantio (hospedeira). Coluna + backfill pela geometria (a área que
            // contém mais vértices do talhão). Talhão sem desenho/sem área fica NULL (legado).
            if (!self::temColuna('talhoes', 'area_plantio_id')) {
                Database::executar('ALTER TABLE talhoes ADD COLUMN area_plantio_id INT NULL AFTER imovel_id');
                Database::executar('ALTER TABLE talhoes ADD CONSTRAINT fk_talhoes_area_plantio FOREIGN KEY (area_plantio_id) REFERENCES areas_plantio(id) ON DELETE SET NULL');
            }
            $talhoes = Database::todos(
                'SELECT id, imovel_id, contorno FROM talhoes WHERE area_plantio_id IS NULL AND contorno IS NOT NULL AND imovel_id IS NOT NULL'
            );
            $porImovel = [];
            foreach ($talhoes as $t) {
                $pts = json_decode((string) $t['contorno'], true);
                if (!is_array($pts) || count($pts) < 3) {
                    continue;
                }
                $imId = (int) $t['imovel_id'];
                $porImovel[$imId] ??= \App\Services\AreaPlantioService::areasDoImovel($imId);
                $host = \App\Services\AreaPlantioService::areaHospedeira($pts, $porImovel[$imId]);
                if ($host !== null) {
                    Database::executar('UPDATE talhoes SET area_plantio_id = ? WHERE id = ?', [(int) $host['id'], (int) $t['id']]);
                }
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '45')
                 ON DUPLICATE KEY UPDATE valor = '45'"
            );
        }
        if ($versao < 46) {
            // ÁREAS DE NÃO PLANTIO (pedido do teste de campo: a meia-lua de mato dentro da
            // área de plantio): polígonos com tipo (mata, APP, açude, sede, estrada, outro)
            // dentro da divisa, descontados da área de plantio e dos talhões que os contêm.
            Database::executar(
                'CREATE TABLE IF NOT EXISTS areas_nao_plantio (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   imovel_id INT NOT NULL,
                   nome VARCHAR(120) NOT NULL DEFAULT \'Área de não plantio\',
                   tipo VARCHAR(20) NOT NULL DEFAULT \'mata\',
                   contorno TEXT NOT NULL,
                   area_gps DECIMAL(10,2) NOT NULL DEFAULT 0,
                   ordem INT NOT NULL DEFAULT 0,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   INDEX idx_areas_nao_plantio_imovel (imovel_id),
                   FOREIGN KEY (imovel_id) REFERENCES imoveis(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '46')
                 ON DUPLICATE KEY UPDATE valor = '46'"
            );
        }
        if ($versao < 47) {
            // USO da área (pedido do teste de campo: "essa área é reflorestamento; precisamos
            // marcar reflorestamento e culturas perenes, nem sempre é área de plantio"):
            // lavoura (anual, talhões por safra) | perene (maçã, uva, erva-mate) |
            // reflorestamento (pinus, eucalipto), com a cultura na própria área.
            if (!self::temColuna('areas_plantio', 'uso')) {
                Database::executar("ALTER TABLE areas_plantio ADD COLUMN uso VARCHAR(20) NOT NULL DEFAULT 'lavoura' AFTER nome");
            }
            if (!self::temColuna('areas_plantio', 'cultura_id')) {
                Database::executar('ALTER TABLE areas_plantio ADD COLUMN cultura_id INT NULL AFTER uso');
                Database::executar('ALTER TABLE areas_plantio ADD CONSTRAINT fk_areas_plantio_cultura FOREIGN KEY (cultura_id) REFERENCES culturas(id) ON DELETE SET NULL');
            }
            foreach (['Maçã', 'Uva', 'Erva-mate', 'Pinus', 'Eucalipto'] as $cultura) {
                if (!Database::valor('SELECT 1 FROM culturas WHERE nome = ?', [$cultura])) {
                    Database::executar('INSERT INTO culturas (nome) VALUES (?)', [$cultura]);
                }
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '47')
                 ON DUPLICATE KEY UPDATE valor = '47'"
            );
        }
        if ($versao < 48) {
            // Aba "Talhões" (pedido do teste de campo): talhão lançado por ÁREA com cultura,
            // CULTIVAR e finalidade; finalidades "Perene" e "Reflorestamento" para as áreas desse uso.
            if (!self::temColuna('talhoes', 'cultivar')) {
                Database::executar('ALTER TABLE talhoes ADD COLUMN cultivar VARCHAR(80) NULL AFTER cultura_id');
            }
            foreach ([['Perene', 6], ['Reflorestamento', 7]] as [$nome, $ordem]) {
                if (!Database::valor('SELECT 1 FROM finalidades WHERE nome = ?', [$nome])) {
                    Database::executar('INSERT INTO finalidades (nome, ordem) VALUES (?, ?)', [$nome, $ordem]);
                }
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '48')
                 ON DUPLICATE KEY UPDATE valor = '48'"
            );
        }
        if ($versao < 49) {
            // Camadas ambientais do CAR (pedido do teste de campo): APP, Reserva Legal, Vegetação
            // nativa e Servidão do zip do SICAR viram áreas de não plantio (origem 'car', com o tema).
            // Elas se SOBREPÕEM (APP dentro da vegetação nativa), então o desconto passa a ser por
            // UNIÃO — com cache da área líquida por área de plantio e do não plantio por imóvel.
            if (!self::temColuna('areas_nao_plantio', 'origem')) {
                Database::executar("ALTER TABLE areas_nao_plantio ADD COLUMN origem VARCHAR(10) NOT NULL DEFAULT 'manual' AFTER area_gps");
            }
            if (!self::temColuna('areas_nao_plantio', 'tema')) {
                Database::executar('ALTER TABLE areas_nao_plantio ADD COLUMN tema VARCHAR(160) NULL AFTER origem');
            }
            if (!self::temColuna('areas_plantio', 'area_liquida')) {
                Database::executar('ALTER TABLE areas_plantio ADD COLUMN area_liquida DECIMAL(10,2) NULL AFTER area_gps');
            }
            if (!self::temColuna('imoveis', 'nao_plantio_ha')) {
                Database::executar('ALTER TABLE imoveis ADD COLUMN nao_plantio_ha DECIMAL(10,2) NULL AFTER area_plantio_gps');
            }
            // Backfill dos caches nos imóveis que já têm áreas de não plantio (poucos; sem exclusão o cálculo é direto)
            try {
                foreach (Database::todos('SELECT DISTINCT imovel_id FROM areas_nao_plantio') as $r) {
                    \App\Services\AreaPlantioService::sincronizarLiquidas((int) $r['imovel_id']);
                }
            } catch (\Throwable $e) {
                error_log('migração v49: backfill das áreas líquidas falhou: ' . $e->getMessage());
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '49')
                 ON DUPLICATE KEY UPDATE valor = '49'"
            );
        }
        if ($versao < 50) {
            // Todas as feições ambientais do zip do SICAR no mapa (pedido do teste de campo:
            // "implemente todas as opções desse arquivo no mapa") — referência ligável no croqui
            // e lista na ficha; reimportar o CAR substitui.
            Database::executar(
                'CREATE TABLE IF NOT EXISTS imovel_camadas_car (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   imovel_id INT NOT NULL,
                   camada VARCHAR(60) NOT NULL,
                   classe VARCHAR(30) NOT NULL,
                   tema VARCHAR(160) NULL,
                   geom_tipo VARCHAR(10) NOT NULL DEFAULT \'poligono\',
                   geometria MEDIUMTEXT NOT NULL,
                   area_ha DECIMAL(10,2) NULL,
                   ordem INT NOT NULL DEFAULT 0,
                   INDEX idx_imovel_camadas_car (imovel_id),
                   FOREIGN KEY (imovel_id) REFERENCES imoveis(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '50')
                 ON DUPLICATE KEY UPDATE valor = '50'"
            );
        }
        if ($versao < 51) {
            // Safra do plantio (pedido do teste de campo: "precisamos informar qual a safra o
            // plantio pertence — 2025/2025, 2025/2026, 2026/2026, 2026/2027"): texto AAAA/AAAA no
            // talhão (uso atual) e no registro de plantio; a safra_id comercial segue à parte.
            if (!self::temColuna('talhoes', 'safra')) {
                Database::executar('ALTER TABLE talhoes ADD COLUMN safra VARCHAR(9) NULL AFTER cultivar');
            }
            if (!self::temColuna('plantios', 'safra')) {
                Database::executar('ALTER TABLE plantios ADD COLUMN safra VARCHAR(9) NULL AFTER safra_id');
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '51')
                 ON DUPLICATE KEY UPDATE valor = '51'"
            );
        }
        if ($versao < 52) {
            // Atividades de campo por talhão: aplicações/adubações com produto, dose e data
            // (sem R$ — o custo individual do produtor segue fechado para o campo).
            Database::executar(
                "CREATE TABLE IF NOT EXISTS atividades_campo (
                  id INT AUTO_INCREMENT PRIMARY KEY,
                  uuid VARCHAR(36) NULL COMMENT 'gerado no formulário: o mesmo envio repetido não duplica',
                  talhao_id INT NOT NULL,
                  plantio_id INT NULL COMMENT 'plantio que estava no talhão na data (preenchido pelo servidor)',
                  safra VARCHAR(9) NULL COMMENT 'AAAA/AAAA, como em plantios.safra',
                  tipo VARCHAR(30) NOT NULL COMMENT 'AtividadeCampoService::TIPOS',
                  data_atividade DATE NOT NULL,
                  area_ha DECIMAL(10,2) NULL,
                  alvo VARCHAR(160) NULL COMMENT 'praga, doença ou planta daninha',
                  observacao VARCHAR(1000) NULL,
                  usuario_id INT NULL,
                  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  UNIQUE KEY uk_atividade_uuid (uuid),
                  KEY idx_atividade_talhao (talhao_id, data_atividade),
                  CONSTRAINT fk_atividade_talhao FOREIGN KEY (talhao_id) REFERENCES talhoes(id) ON DELETE CASCADE,
                  CONSTRAINT fk_atividade_plantio FOREIGN KEY (plantio_id) REFERENCES plantios(id) ON DELETE SET NULL,
                  CONSTRAINT fk_atividade_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
                ) ENGINE=InnoDB"
            );
            Database::executar(
                "CREATE TABLE IF NOT EXISTS atividade_produtos (
                  id INT AUTO_INCREMENT PRIMARY KEY,
                  atividade_id INT NOT NULL,
                  produto_id INT NULL COMMENT 'catálogo, quando o nome confere; senão só o texto',
                  nome VARCHAR(160) NOT NULL,
                  dose DECIMAL(10,3) NULL,
                  unidade VARCHAR(20) NULL,
                  ordem TINYINT NOT NULL DEFAULT 1,
                  CONSTRAINT fk_ativ_prod_atividade FOREIGN KEY (atividade_id) REFERENCES atividades_campo(id) ON DELETE CASCADE,
                  CONSTRAINT fk_ativ_prod_produto FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE SET NULL
                ) ENGINE=InnoDB"
            );
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('schema_versao', '52')
                 ON DUPLICATE KEY UPDATE valor = '52'"
            );
        }
    }

    /** Apaga cópias idênticas de talhão (mantém a de menor id), poupando as que têm histórico. */
    private static function removerTalhoesDuplicados(): int
    {
        $grupos = Database::todos(
            'SELECT propriedade_id, imovel_id, nome, contorno, area_ha, MIN(id) AS manter, COUNT(*) AS n
               FROM talhoes
              GROUP BY propriedade_id, imovel_id, nome, contorno, area_ha
             HAVING COUNT(*) > 1'
        );
        $removidos = 0;
        foreach ($grupos as $g) {
            $copias = Database::todos(
                'SELECT id FROM talhoes
                  WHERE propriedade_id = ? AND imovel_id <=> ? AND nome = ? AND contorno <=> ? AND area_ha <=> ? AND id <> ?',
                [(int) $g['propriedade_id'], $g['imovel_id'], $g['nome'], $g['contorno'], $g['area_ha'], (int) $g['manter']]
            );
            foreach ($copias as $c) {
                $id = (int) $c['id'];
                $temHistorico = (int) Database::valor('SELECT COUNT(*) FROM visitas WHERE talhao_id = ?', [$id]) > 0
                    || (int) Database::valor('SELECT COUNT(*) FROM plantios WHERE talhao_id = ?', [$id]) > 0;
                if (!$temHistorico && self::temTabela('lavoura_safra')) {
                    try {
                        $temHistorico = (int) Database::conexaoCusto()->query('SELECT COUNT(*) FROM lavoura_safra WHERE talhao_id = ' . $id)->fetchColumn() > 0;
                    } catch (\Throwable $e) {
                        $temHistorico = true; // sem acesso à tabela sob firewall: na dúvida, não apaga
                    }
                }
                if ($temHistorico) {
                    continue;
                }
                Database::executar('DELETE FROM talhoes WHERE id = ?', [$id]);
                $removidos++;
            }
        }
        if ($removidos > 0) {
            error_log("[CRM][migracao v43] talhões duplicados removidos: {$removidos}");
        }
        return $removidos;
    }

    /**
     * Semeia dados fictícios do Custo da Lavoura + NF (só em banco já instalado e
     * ainda sem lavoura). Escritas nas tabelas SOB FIREWALL vão pela conexão de
     * custo (funciona com a credencial comercial enquanto o firewall não é
     * aplicado, e com a privilegiada depois).
     */
    private static function seedDemoCustoNf(): void
    {
        if (!self::temTabela('lavoura_safra') || !self::temTabela('custo_preset')) {
            return;
        }
        $custo = Database::conexaoCusto();
        if ((int) $custo->query('SELECT COUNT(*) FROM lavoura_safra')->fetchColumn() > 0) {
            return; // já há lavoura (piloto real ou re-execução) — não mexe
        }
        if ((int) Database::valor('SELECT COUNT(*) FROM custo_preset') === 0) {
            return; // sem preset não há de onde copiar o custo
        }

        // 6 cooperados-demo em Concórdia (garante k-anônimo ≥5 no Custo Regional,
        // somados aos seeds 1/3/6). Idempotente pela marca no e-mail.
        for ($i = 1; $i <= 6; $i++) {
            $email = "demo{$i}@cooperado.demo";
            if ((int) Database::valor('SELECT COUNT(*) FROM clientes WHERE email = ?', [$email]) === 0) {
                Database::executar(
                    "INSERT INTO clientes (nome, situacao, cpf_cnpj, email, municipio, estado, filial_id,
                        nivel_tecnologico, responsavel_id)
                     VALUES (?, 'Associado', ?, ?, 'Concórdia', 'SC', 1, 'Médio', 5)",
                    ["Cooperado Demo {$i}", sprintf('900.000.%03d-%02d', $i, $i), $email]
                );
            }
        }
        $produtores = array_map('intval', array_column(
            Database::todos("SELECT id FROM clientes WHERE id <= 8 OR email LIKE '%@cooperado.demo' ORDER BY id"),
            'id'
        ));

        // Preset da Soja por CÓDIGO (para variar o custo por produtor com um fator)
        $presetSoja = [];
        foreach (Database::todos(
            "SELECT p.cat_item_id, p.valor_ha FROM custo_preset p WHERE p.cultura = 'Soja'"
        ) as $r) {
            $presetSoja[(int) $r['cat_item_id']] = (float) $r['valor_ha'];
        }
        if (!$presetSoja) {
            return;
        }

        $insLav = $custo->prepare(
            "INSERT INTO lavoura_safra (produtor_id, safra, cultura, area_ha, produtividade_esperada,
                preco_referencia, base_custo_padrao) VALUES (?, '2025/26', 'Soja', ?, ?, 132, 'ct')"
        );
        $insCusto = $custo->prepare(
            "INSERT INTO lavoura_custo (lavoura_safra_id, cat_item_id, valor_ha, fonte) VALUES (?, ?, ?, 'preset')"
        );
        $n = 0;
        foreach ($produtores as $pid) {
            // área 22..47 ha (faixa 20_50), produtividade e fator de custo variados
            $area = 22 + ($pid * 37) % 26;
            $prod = 55 + ($pid * 13) % 12;
            $fator = 0.9 + (($pid * 7) % 25) / 100; // 0,90..1,14
            $insLav->execute([$pid, $area, $prod]);
            $lavId = (int) $custo->lastInsertId();
            foreach ($presetSoja as $catId => $valor) {
                $insCusto->execute([$lavId, $catId, round($valor * $fator, 2)]);
            }
            $n++;
        }

        // Cliente 1 (Pedro Produtor no Portal): 1 cenário salvo + autorização de NF
        // ativa + 2 notas fiscais para revisar/aplicar.
        $lav1 = (int) $custo->query(
            "SELECT id FROM lavoura_safra WHERE produtor_id = 1 ORDER BY id LIMIT 1"
        )->fetchColumn();
        if ($lav1 > 0 && class_exists(\App\Services\CustoMotorService::class)) {
            $l = Database::conexaoCusto()->query(
                "SELECT area_ha, produtividade_esperada, preco_referencia FROM lavoura_safra WHERE id = {$lav1}"
            )->fetch();
            $ctHa = (float) $custo->query(
                "SELECT COALESCE(SUM(valor_ha),0) FROM lavoura_custo WHERE lavoura_safra_id = {$lav1}"
            )->fetchColumn();
            $calc = \App\Services\CustoMotorService::calcular(
                (float) $l['area_ha'], (float) $l['produtividade_esperada'], (float) $l['preco_referencia'], $ctHa, 0.40, 131
            );
            $matriz = \App\Services\CustoMotorService::matriz(
                (float) $l['area_ha'], (float) $l['produtividade_esperada'], (float) $l['preco_referencia'], $ctHa, 0.40, 131
            );
            $custo->prepare(
                "INSERT INTO lavoura_cenario (lavoura_safra_id, nome, pct_travado, preco_travado, base_custo,
                    versao_motor, resultado_json) VALUES (?, 'Cenário demonstração', 0.4000, 131, 'ct', ?, ?)"
            )->execute([$lav1, \App\Services\CustoMotorService::VERSAO,
                json_encode(['entrada' => ['custo_ha' => $ctHa], 'calculo' => $calc, 'matriz' => $matriz], JSON_UNESCAPED_UNICODE)]);
        }

        // Autorização fiscal ativa do cliente 1 (Portal mostra a captura ligada)
        $custo->prepare(
            "INSERT INTO produtor_autorizacao_fiscal (produtor_id, provedor, status, procuracao_ref, dt_autorizacao)
             VALUES (1, 'local', 'ativa', 'demo:1', NOW())
             ON DUPLICATE KEY UPDATE status = 'ativa'"
        )->execute();

        // 2 NF-e demo (destinatário = cliente 1), com itens p/ revisar/aplicar
        $doc = $custo->prepare(
            "INSERT INTO nfe_documento (chave_acesso, produtor_id, emit_cnpj, emit_nome, serie, numero,
                dt_emissao, valor_total, natureza_op, fonte, situacao)
             VALUES (?, 1, ?, ?, '1', ?, ?, ?, 'VENDA DE INSUMOS', 'dfe', 'capturada')"
        );
        $item = $custo->prepare(
            "INSERT INTO nfe_item (nfe_id, n_item, descricao, ncm, cfop, unidade, quantidade, valor_unit, valor_total, status_map)
             VALUES (?,?,?,?,?,?,?,?,?, 'sugerido')"
        );
        $catPorCod = [];
        foreach (Database::todos("SELECT id, codigo FROM cat_item_custo") as $c) {
            $catPorCod[$c['codigo']] = (int) $c['id'];
        }
        $notasDemo = [
            ['3526071234567800019955001' . '0000000000000000011', '01234567000189', 'Agroinsumos Oeste Ltda', '10231', '2026-06-18 09:20:00', 36952.00, [
                ['FERTILIZANTE NPK 09-20-15 BIG BAG 1T', '31052000', 'TON', 10, 3250.0, 32500.00],
                ['HERBICIDA GLIFOSATO 720 WG 5KG', '38089329', 'UN', 24, 185.5, 4452.00],
            ]],
            ['3526071234567800019955001' . '0000000000000000022', '77665544000122', 'Sementes do Vale S.A.', '20044', '2026-06-25 14:05:00', 28800.00, [
                ['SEMENTE DE SOJA 58I60 IPRO SC 40KG', '12099000', 'SC', 320, 90.0, 28800.00],
            ]],
        ];
        foreach ($notasDemo as [$chave, $cnpj, $nome, $numero, $dt, $total, $itens]) {
            $doc->execute([$chave, $cnpj, $nome, $numero, $dt, $total]);
            $nfeId = (int) $custo->lastInsertId();
            $ni = 1;
            foreach ($itens as [$desc, $ncm, $un, $q, $vu, $vt]) {
                $item->execute([$nfeId, $ni++, $desc, $ncm, '5102', $un, $q, $vu, $vt]);
            }
        }

        // Cotações de mercado do dia (Portal mostra CEPEA/B3/Copérdia; §8)
        foreach ([
            ['Soja', 'cepea', '', 130.40], ['Soja', 'b3', 'maio/26', 134.10], ['Soja', 'coperdia', '', 131.00],
            ['Milho', 'cepea', '', 60.80], ['Milho', 'b3', 'julho/26', 63.50], ['Milho', 'coperdia', '', 61.20],
        ] as [$cult, $fonte, $venc, $preco]) {
            Database::executar(
                "INSERT INTO ref_mercado (cultura, fonte, vencimento, preco, dt_cotacao)
                 VALUES (?,?,?,?, CURDATE()) ON DUPLICATE KEY UPDATE preco = VALUES(preco)",
                [$cult, $fonte, $venc, $preco]
            );
        }

        // Publica o agregado regional (k-anônimo) já pronto para o Gerencial
        if (class_exists(\App\Services\AgregacaoCustoService::class)) {
            \App\Services\AgregacaoCustoService::executar('2025/26');
        }
        error_log("[CRM] seed demo custo/NF: {$n} lavouras semeadas");
    }

    /** Fase 6E (refinamento): características fisiológicas por estágio (cartão ilustrado). */
    private static function migrarParaV20(): void
    {
        self::adicionarColuna('fenologia_estagios', 'caracteristicas',
            "caracteristicas VARCHAR(600) NULL COMMENT 'características fisiológicas para identificar a fase no campo' AFTER grupo");
        $textos = [
            [1, 'VE', 'Cotilédones acima do solo e folhas unifolioladas abrindo. Estande ainda em definição — conte plantas por metro.'],
            [1, 'V2-V4', 'Conte os trifólios completamente desenvolvidos: entre 2 e 4. Planta com 15–30 cm, nós bem visíveis.'],
            [1, 'V5+', '5 ou mais trifólios; copa fechando as entrelinhas. Crescimento vegetativo intenso, sem estruturas reprodutivas.'],
            [1, 'R1-R2', 'Flores abertas em qualquer nó (R1) até floração plena com flores nos nós superiores (R2). Flores brancas ou roxas.'],
            [1, 'R3-R4', 'Vagens de 0,5 cm ("canivetinho", R3) a 2 cm (R4) nos 4 nós superiores da haste principal.'],
            [1, 'R5', 'Grãos perceptíveis ao tato dentro das vagens (1–10 mm). Maior demanda de água e nutrientes do ciclo.'],
            [1, 'R6', 'Vagens com grãos verdes preenchendo toda a cavidade. Folhas ainda verdes, início do amarelecimento embaixo.'],
            [1, 'R7-R8', 'Uma vagem madura na haste principal (R7) até 95% das vagens maduras (R8). Folhas caindo, planta dourada.'],
            [2, 'VE', 'Coleóptilo rompendo o solo; plântula com até 2 folhas. Uniformidade de emergência define o potencial.'],
            [2, 'V3-V5', '3 a 5 folhas com colar visível. Ponto de crescimento ainda abaixo do solo — fase que define fileiras da espiga.'],
            [2, 'V6-V8', '6 a 8 folhas com colar; colmo alongando rápido. Espiga em definição de tamanho.'],
            [2, 'V9-VT', 'Folhas superiores enroladas (emborrachamento) até o pendão totalmente visível (VT).'],
            [2, 'R1', 'Cabelos (estilo-estigmas) visíveis fora da espiga — polinização em curso. Fase mais sensível a estresse.'],
            [2, 'R2-R4', "Grão de bolha d'água (R2) a pastoso (R4); linha do leite avançando no grão."],
            [2, 'R5-R6', 'Grão dentado (R5) até a camada preta na base do grão (R6) — maturação fisiológica; planta secando.'],
            [3, 'F1-3', 'Plântulas com 1 a 3 folhas; início da emissão de perfilhos. Conte plantas/m² para avaliar o estande.'],
            [3, 'F4-5', 'Touceira formada com perfilhos eretos; pseudocolmo alongando. Nº de perfilhos define espigas por planta.'],
            [3, 'F6-10', '1º e 2º nós visíveis no colmo; folha bandeira emergindo até o emborrachamento (bota).'],
            [3, 'F10.1-10.5', 'Espiga emergindo da bainha até floração plena — anteras amarelas visíveis. Janela crítica para giberela.'],
            [3, 'F11.1-11.2', 'Grão leitoso a massa mole; espiga verde clareando. Peso do grão em definição.'],
            [3, 'F11.3-11.4', 'Grão duro; planta dourada e nós escurecidos. Ponto de colheita — atenção à umidade e chuvas.'],
        ];
        foreach ($textos as [$cultura, $codigo, $texto]) {
            Database::executar(
                'UPDATE fenologia_estagios SET caracteristicas = ? WHERE cultura_id = ? AND codigo = ? AND caracteristicas IS NULL',
                [$texto, $cultura, $codigo]
            );
        }
    }

    /**
     * Fase 6E (refinamento): macrofases na fenologia (faixas Vegetativo/
     * Reprodutivo etc.) + escala Feekes-Large do trigo.
     */
    private static function migrarParaV19(): void
    {
        self::adicionarColuna('fenologia_estagios', 'grupo',
            "grupo VARCHAR(40) NULL COMMENT 'macrofase exibida como faixa (ex.: Vegetativo, Reprodutivo)' AFTER ordem");
        // Backfill soja/milho: códigos R* são reprodutivos, o resto vegetativo
        Database::executar(
            "UPDATE fenologia_estagios SET grupo = CASE WHEN codigo LIKE 'R%' THEN 'Reprodutivo' ELSE 'Vegetativo' END
              WHERE grupo IS NULL AND cultura_id IN (1,2)"
        );
        // Trigo (Feekes-Large) — só se a cultura 3 existir e ainda não tiver fenologia
        // (guard evita erro de FK travar a migração num banco com seed alterado)
        if (!Database::valor('SELECT 1 FROM culturas WHERE id = 3')
            || (int) Database::valor('SELECT COUNT(*) FROM fenologia_estagios WHERE cultura_id = 3') > 0) {
            return;
        }
        $estagios = [
            ['F1-3', 'Afilhamento inicial', 0, 30, 'Emergência ao início do afilhamento — estabelecimento do estande', 1, 'Afilhamento',
                [['Avaliar estande (plantas/m²)', 1, 'Contar plantas/m² e comparar com a meta da cultivar; falhas comprometem o rendimento.'],
                 ['Herbicida pós-emergente (azevém/nabo)', 3, 'Controlar cedo — a matocompetição no afilhamento reduz perfilhos.']]],
            ['F4-5', 'Afilhamento pleno', 31, 45, 'Perfilhos formados — define o nº de espigas por planta', 2, 'Afilhamento',
                [['1ª adubação nitrogenada de cobertura', 2, 'N no afilhamento define espigas por planta.']]],
            ['F6-10', 'Alongamento do colmo', 46, 70, 'Crescimento do colmo e da espiga — proteção da folha bandeira', 3, 'Alongamento',
                [['2ª cobertura de nitrogênio', 2, 'Completar o N no início do alongamento conforme expectativa de produtividade.'],
                 ['1ª aplicação de fungicida (manchas foliares)', 4, 'Proteger a folha bandeira — principal fonte de enchimento do grão.'],
                 ['Monitorar pulgões', 5, 'Vetores de viroses (nanismo-amarelo); controlar pelo nível de dano.']]],
            ['F10.1-10.5', 'Espigamento e florescimento', 71, 85, 'Espiga emergida e floração — janela crítica da giberela', 4, 'Espigamento',
                [['Fungicida para giberela', 4, 'Aplicar no espigamento/floração, especialmente com molhamento prolongado — janela crítica.']]],
            ['F11.1-11.2', 'Enchimento de grãos', 86, 110, 'Grão leitoso a massa mole — define o peso do grão', 5, 'Enchimento',
                [['Monitorar percevejos e lagartas da espiga', 5, 'Dano direto ao grão no enchimento; amostrar semanalmente.']]],
            ['F11.3-11.4', 'Maturação', 111, 135, 'Massa dura à maturação de colheita', 6, 'Maturação',
                [['Planejar colheita: umidade e germinação na espiga', null, 'Colher na janela para preservar PH e evitar germinação na espiga com chuva.']]],
        ];
        foreach ($estagios as [$codigo, $nome, $ini, $fim, $desc, $ordem, $grupo, $manejos]) {
            Database::executar(
                'INSERT INTO fenologia_estagios (cultura_id, codigo, nome, dias_inicio, dias_fim, descricao, ordem, grupo)
                 VALUES (3,?,?,?,?,?,?,?)',
                [$codigo, $nome, $ini, $fim, $desc, $ordem, $grupo]
            );
            $estagioId = Database::ultimoId();
            foreach ($manejos as [$titulo, $familiaId, $orientacao]) {
                Database::executar(
                    'INSERT INTO manejos_fase (estagio_id, titulo, familia_id, orientacao, eh_checklist) VALUES (?,?,?,?,1)',
                    [$estagioId, $titulo, $familiaId, $orientacao]
                );
            }
        }
    }

    /**
     * Fase 6E: linha do tempo da cultura — plantios por talhão, estágios
     * fenológicos de referência, manejos por fase e checklist da visita.
     * Seeda só a REFERÊNCIA (fenologia/manejos); plantios são dados do usuário.
     */
    private static function migrarParaV18(): void
    {
        if (!self::temTabela('plantios')) {
            Database::executar(
                'CREATE TABLE plantios (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   talhao_id INT NOT NULL,
                   cultura_id INT NOT NULL,
                   safra_id INT,
                   data_plantio DATE NOT NULL,
                   cultivar VARCHAR(120),
                   encerrado TINYINT(1) NOT NULL DEFAULT 0,
                   colhido_em DATE NULL,
                   produtividade DECIMAL(10,2) NULL COMMENT "sacas/ha colhidas (informada no encerramento)",
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   FOREIGN KEY (talhao_id) REFERENCES talhoes(id) ON DELETE CASCADE,
                   FOREIGN KEY (cultura_id) REFERENCES culturas(id),
                   FOREIGN KEY (safra_id) REFERENCES safras(id)
                 ) ENGINE=InnoDB'
            );
        }
        if (!self::temTabela('fenologia_estagios')) {
            Database::executar(
                'CREATE TABLE fenologia_estagios (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   cultura_id INT NOT NULL,
                   codigo VARCHAR(12) NOT NULL,
                   nome VARCHAR(120) NOT NULL,
                   dias_inicio SMALLINT NOT NULL,
                   dias_fim SMALLINT NOT NULL,
                   descricao VARCHAR(255),
                   ordem SMALLINT NOT NULL DEFAULT 0,
                   FOREIGN KEY (cultura_id) REFERENCES culturas(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
        }
        if (!self::temTabela('manejos_fase')) {
            Database::executar(
                'CREATE TABLE manejos_fase (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   estagio_id INT NOT NULL,
                   titulo VARCHAR(160) NOT NULL,
                   familia_id INT NULL,
                   orientacao VARCHAR(500),
                   eh_checklist TINYINT(1) NOT NULL DEFAULT 1,
                   FOREIGN KEY (estagio_id) REFERENCES fenologia_estagios(id) ON DELETE CASCADE,
                   FOREIGN KEY (familia_id) REFERENCES familias_produto(id)
                 ) ENGINE=InnoDB'
            );
        }
        if (!self::temTabela('visita_checklist')) {
            Database::executar(
                'CREATE TABLE visita_checklist (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   visita_id INT NOT NULL,
                   manejo_id INT NOT NULL,
                   situacao ENUM("OK","Atenção","Crítico","N/A") NOT NULL,
                   observacao VARCHAR(255),
                   UNIQUE KEY uq_visita_manejo (visita_id, manejo_id),
                   FOREIGN KEY (visita_id) REFERENCES visitas(id) ON DELETE CASCADE,
                   FOREIGN KEY (manejo_id) REFERENCES manejos_fase(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
        }
        // Seed da referência (só se vazio — nunca sobrescreve ajustes locais)
        if ((int) Database::valor('SELECT COUNT(*) FROM fenologia_estagios') === 0) {
            Database::executar(
                "INSERT INTO fenologia_estagios (id, cultura_id, codigo, nome, dias_inicio, dias_fim, descricao, ordem) VALUES
                 (1,1,'VE','Emergência',0,10,'Da semeadura à emergência das plântulas',1),
                 (2,1,'V2-V4','Desenvolvimento vegetativo',11,30,'2 a 4 trifólios — definição do estande',2),
                 (3,1,'V5+','Fechamento das entrelinhas',31,44,'Crescimento vegetativo pleno',3),
                 (4,1,'R1-R2','Florescimento',45,59,'Início e plena floração',4),
                 (5,1,'R3-R4','Formação de vagens',60,74,'Canivetinho a vagem formada',5),
                 (6,1,'R5','Enchimento de grãos',75,94,'Fase de maior demanda hídrica e nutricional',6),
                 (7,1,'R6','Grão cheio',95,109,'Grãos com volume máximo',7),
                 (8,1,'R7-R8','Maturação',110,135,'Maturação fisiológica à colheita',8),
                 (9,2,'VE','Emergência',0,8,'Da semeadura à emergência',1),
                 (10,2,'V3-V5','Definição da produtividade',9,25,'Estádio que define o número de fileiras da espiga',2),
                 (11,2,'V6-V8','Desenvolvimento vegetativo',26,40,'Crescimento acelerado do colmo',3),
                 (12,2,'V9-VT','Pré-pendoamento',41,60,'Emborrachamento ao pendoamento',4),
                 (13,2,'R1','Polinização',61,75,'Embonecamento — fase mais sensível a estresse',5),
                 (14,2,'R2-R4','Enchimento de grãos',76,105,'Grão leitoso a pastoso',6),
                 (15,2,'R5-R6','Maturação',106,140,'Formação de dente à maturação fisiológica',7)"
            );
            Database::executar(
                "INSERT INTO manejos_fase (estagio_id, titulo, familia_id, orientacao, eh_checklist) VALUES
                 (1,'Avaliar estande e emergência',1,'Contar população de plantas por metro e comparar com a meta da cultivar; decidir replantio até V2.',1),
                 (1,'Controle de daninhas em pós-emergência inicial',3,'Aplicar com as daninhas pequenas (até 4 folhas); atenção a buva e azevém resistentes.',1),
                 (2,'Herbicida pós-emergente',3,'Completar o controle antes do fechamento; verificar falhas de aplicação.',1),
                 (2,'Monitorar lagartas desfolhadoras',5,'Limite de desfolha na fase vegetativa: 30%.',1),
                 (3,'Adubação foliar com micronutrientes',6,'Mn, Co e Mo conforme análise; aproveitar a entrada do fechamento.',1),
                 (3,'Monitorar doenças de início de ciclo',4,'Oídio e manchas iniciais; registrar pressão para posicionar o programa.',1),
                 (4,'1ª aplicação de fungicida (ferrugem asiática)',4,'Posicionamento preventivo no florescimento; reaplicar em 14–21 dias.',1),
                 (4,'Monitorar percevejos — início',5,'Amostrar com pano de batida; registrar espécies e níveis.',1),
                 (5,'2ª aplicação de fungicida',4,'Sequência do programa; rotacionar mecanismos de ação.',1),
                 (5,'Inseticida para percevejos',5,'Nível de controle: 2 percevejos/pano (1 em campos de semente).',1),
                 (6,'3ª aplicação de fungicida (se houver pressão)',4,'Avaliar pressão de ferrugem e clima antes de fechar o programa.',1),
                 (6,'Percevejo — fase crítica do enchimento',5,'Dano direto no grão: rigor no monitoramento semanal.',1),
                 (6,'Adubação foliar de enchimento',6,'Potássio/nitrogênio foliar conforme demanda.',1),
                 (8,'Dessecação pré-colheita',3,'Aplicar em R7.3 quando indicado; respeitar o período de carência.',1),
                 (8,'Planejar colheita: umidade e perdas',NULL,'Colher entre 13–15% de umidade; regular a plataforma para perdas < 1 sc/ha.',1),
                 (9,'Avaliar estande e emergência',1,'População final define a produtividade; avaliar falhas e replantio.',1),
                 (10,'Adubação nitrogenada de cobertura (1ª)',2,'Aplicar N em V3–V4 — estádio que define as fileiras da espiga.',1),
                 (10,'Herbicida pós-emergente',3,'Milho é sensível à matocompetição inicial; controlar cedo.',1),
                 (10,'Monitorar cigarrinha-do-milho',5,'Vetor dos enfezamentos: controle no início do ciclo.',1),
                 (11,'2ª cobertura nitrogenada',2,'Completar o N até V8 conforme expectativa de produtividade.',1),
                 (11,'Lagarta-do-cartucho',5,'Controlar com dano no cartucho acima de 20% das plantas.',1),
                 (12,'1ª aplicação de fungicida',4,'Pré-pendoamento: proteger folha bandeira e colmo.',1),
                 (12,'Adubação foliar',6,'Complementar micronutrientes no pré-pendoamento.',1),
                 (13,'2ª aplicação de fungicida (doenças foliares)',4,'Proteger a polinização — fase mais sensível a estresse.',1),
                 (14,'Monitorar percevejo barriga-verde e doenças de colmo',5,'Avaliar colmos e grãos; risco de tombamento.',1),
                 (15,'Planejar colheita: umidade e perdas',NULL,'Acompanhar a dry-down; colher na janela para evitar grãos ardidos.',1)"
            );
        }
    }

    /** Fase 5: log de integração (ERP/CAPE). */
    private static function migrarParaV9(): void
    {
        if (!self::temTabela('integracao_log')) {
            Database::executar(
                'CREATE TABLE integracao_log (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   fonte VARCHAR(40) NOT NULL,
                   entidade VARCHAR(60) NOT NULL,
                   direcao ENUM("Importação","Exportação") NOT NULL DEFAULT "Importação",
                   status ENUM("Sucesso","Parcial","Erro") NOT NULL DEFAULT "Sucesso",
                   registros INT NOT NULL DEFAULT 0,
                   mensagem VARCHAR(255),
                   usuario_id INT NULL,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
                 ) ENGINE=InnoDB'
            );
        }
    }

    /** Fase 4: agenda, notificações e vínculo do Produtor ao cliente (portal). */
    private static function migrarParaV8(): void
    {
        self::adicionarColuna('usuarios', 'cliente_id', 'cliente_id INT NULL AFTER categoria_reembolso_id');
        if (!self::temTabela('agenda_eventos')) {
            Database::executar(
                'CREATE TABLE agenda_eventos (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   usuario_id INT NOT NULL,
                   cliente_id INT NULL,
                   tipo ENUM("Visita","Reunião","Tarefa","Entrega","Cobrança","Outro") NOT NULL DEFAULT "Visita",
                   titulo VARCHAR(160) NOT NULL,
                   data DATE NOT NULL,
                   hora TIME NULL,
                   status ENUM("Pendente","Concluído","Cancelado") NOT NULL DEFAULT "Pendente",
                   descricao VARCHAR(255),
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   FOREIGN KEY (usuario_id) REFERENCES usuarios(id),
                   FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE SET NULL
                 ) ENGINE=InnoDB'
            );
        }
        if (!self::temTabela('notificacoes')) {
            Database::executar(
                'CREATE TABLE notificacoes (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   usuario_id INT NOT NULL,
                   tipo VARCHAR(40) NOT NULL,
                   titulo VARCHAR(160) NOT NULL,
                   texto VARCHAR(255),
                   link VARCHAR(160),
                   lida TINYINT(1) NOT NULL DEFAULT 0,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
                   INDEX idx_notif_usuario (usuario_id, lida)
                 ) ENGINE=InnoDB'
            );
        }
    }

    /** Fase 3 (ajuste): municípios pré-cadastrados (UF atrelado ao município). */
    private static function migrarParaV7(): void
    {
        if (!self::temTabela('municipios')) {
            Database::executar(
                'CREATE TABLE municipios (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   nome VARCHAR(120) NOT NULL,
                   estado CHAR(2) NOT NULL,
                   ativo TINYINT(1) NOT NULL DEFAULT 1,
                   UNIQUE KEY uk_municipio (nome, estado)
                 ) ENGINE=InnoDB'
            );
        }
        if ((int) Database::valor('SELECT COUNT(*) FROM municipios') === 0) {
            Database::executar(
                "INSERT IGNORE INTO municipios (nome, estado) VALUES
                 ('Concórdia','SC'),('Seara','SC'),('Chapecó','SC'),('Ipumirim','SC'),('Itá','SC'),
                 ('Arabutã','SC'),('Lindóia do Sul','SC'),('Irani','SC'),('Presidente Castello Branco','SC'),
                 ('Peritiba','SC'),('Piratuba','SC'),('Alto Bela Vista','SC'),('Xavantina','SC'),('Arvoredo','SC'),
                 ('Paial','SC'),('Ipira','SC'),('Jaborá','SC'),('Xanxerê','SC'),('Xaxim','SC'),('Coronel Freitas','SC'),
                 ('Águas de Chapecó','SC'),('Nova Erechim','SC'),('Cordilheira Alta','SC'),('Guatambú','SC'),
                 ('Erval Velho','SC'),('Joaçaba','SC'),('Capinzal','SC'),('Ouro','SC'),('Marcelino Ramos','RS'),('Erechim','RS')"
            );
        }
    }

    /** Fase 3 (ajuste): pré-cadastro de prospecto e amarração da KM com a visita. */
    private static function migrarParaV6(): void
    {
        self::adicionarColuna('clientes', 'prospecto', 'prospecto TINYINT(1) NOT NULL DEFAULT 0 AFTER limite_credito');
        self::adicionarColuna('quilometragem', 'visita_id', 'visita_id INT NULL AFTER veiculo_id');
    }

    /** Fase 3 (ajuste): refeições por tipo com reembolso por categoria/tipo e comprovante. */
    private static function migrarParaV5(): void
    {
        self::adicionarColuna('refeicoes', 'hora', 'hora TIME NULL AFTER data');
        self::adicionarColuna('refeicoes', 'tipo',
            "tipo ENUM('Café','Almoço','Lanche','Janta') NOT NULL DEFAULT 'Almoço' AFTER hora");
        self::adicionarColuna('refeicoes', 'valor_reembolso', 'valor_reembolso DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER valor');
        self::adicionarColuna('refeicoes', 'comprovante', 'comprovante VARCHAR(255) NULL AFTER valor_reembolso');
        self::adicionarColuna('prestacao_contas', 'total_refeicoes_gasto',
            'total_refeicoes_gasto DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total_km_valor');

        if (!self::temTabela('reembolso_refeicoes')) {
            Database::executar(
                'CREATE TABLE reembolso_refeicoes (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   categoria_reembolso_id INT NOT NULL,
                   tipo ENUM("Café","Almoço","Lanche","Janta") NOT NULL,
                   valor DECIMAL(8,2) NOT NULL DEFAULT 0,
                   UNIQUE KEY uk_reembolso_ref (categoria_reembolso_id, tipo),
                   FOREIGN KEY (categoria_reembolso_id) REFERENCES categorias_reembolso(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
        }

        // Semente dos valores por tipo a partir do teto_refeicao existente (só se vazio)
        if ((int) Database::valor('SELECT COUNT(*) FROM reembolso_refeicoes') === 0) {
            $categorias = Database::todos('SELECT id, teto_refeicao FROM categorias_reembolso');
            foreach ($categorias as $c) {
                $teto = (float) $c['teto_refeicao'];
                // Distribui um valor razoável por tipo com base no teto (almoço/janta cheios, café/lanche parciais)
                $valores = [
                    'Café' => round($teto * 0.35, 2),
                    'Almoço' => $teto,
                    'Lanche' => round($teto * 0.35, 2),
                    'Janta' => round($teto * 0.85, 2),
                ];
                foreach ($valores as $tipo => $valor) {
                    Database::executar(
                        'INSERT IGNORE INTO reembolso_refeicoes (categoria_reembolso_id, tipo, valor) VALUES (?,?,?)',
                        [(int) $c['id'], $tipo, $valor]
                    );
                }
            }
        }
    }

    /** Fase 3 (ajuste): veículos por usuário e destino estruturado na quilometragem. */
    private static function migrarParaV4(): void
    {
        if (!self::temTabela('veiculos')) {
            Database::executar(
                'CREATE TABLE veiculos (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   usuario_id INT NOT NULL,
                   descricao VARCHAR(120) NOT NULL,
                   placa VARCHAR(20),
                   ativo TINYINT(1) NOT NULL DEFAULT 1,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
        }
        self::adicionarColuna('quilometragem', 'veiculo_id', 'veiculo_id INT NULL AFTER prestacao_id');
        self::adicionarColuna('quilometragem', 'tipo_destino',
            "tipo_destino ENUM('Produtor','Filial','Lugar') NOT NULL DEFAULT 'Lugar' AFTER valor");
        self::adicionarColuna('quilometragem', 'filial_id', 'filial_id INT NULL AFTER cliente_id');
        self::adicionarColuna('quilometragem', 'prospecto', 'prospecto VARCHAR(160) NULL AFTER filial_id');
    }

    /** Fase 3: reembolso por categoria, despesas (KM/refeições), prestação de contas, reclamações e documentos. */
    private static function migrarParaV3(): void
    {
        if (!self::temTabela('categorias_reembolso')) {
            Database::executar(
                'CREATE TABLE categorias_reembolso (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   nome VARCHAR(80) NOT NULL,
                   valor_km DECIMAL(8,2) NOT NULL DEFAULT 0,
                   teto_refeicao DECIMAL(8,2) NOT NULL DEFAULT 0,
                   ativo TINYINT(1) NOT NULL DEFAULT 1,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                 ) ENGINE=InnoDB'
            );
        }
        self::adicionarColuna('usuarios', 'categoria_reembolso_id',
            'categoria_reembolso_id INT NULL AFTER telefone');

        if (!self::temTabela('prestacao_contas')) {
            Database::executar(
                'CREATE TABLE prestacao_contas (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   usuario_id INT NOT NULL,
                   ano SMALLINT NOT NULL,
                   mes TINYINT NOT NULL,
                   total_km DECIMAL(10,1) NOT NULL DEFAULT 0,
                   total_km_valor DECIMAL(12,2) NOT NULL DEFAULT 0,
                   total_refeicoes DECIMAL(12,2) NOT NULL DEFAULT 0,
                   total_geral DECIMAL(12,2) NOT NULL DEFAULT 0,
                   status ENUM("Aberta","Enviada","Aprovada","Rejeitada") NOT NULL DEFAULT "Aberta",
                   observacao VARCHAR(255),
                   enviado_em DATETIME NULL,
                   avaliado_por INT NULL,
                   avaliado_em DATETIME NULL,
                   parecer VARCHAR(255),
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   UNIQUE KEY uk_prestacao (usuario_id, ano, mes),
                   FOREIGN KEY (usuario_id) REFERENCES usuarios(id),
                   FOREIGN KEY (avaliado_por) REFERENCES usuarios(id)
                 ) ENGINE=InnoDB'
            );
        }

        // Colunas novas em tabelas criadas na Fase 1 (sem telas até agora)
        self::adicionarColuna('reclamacoes', 'usuario_id', 'usuario_id INT NULL AFTER cliente_id');
        self::adicionarColuna('reclamacoes', 'parecer', 'parecer TEXT NULL');
        self::adicionarColuna('reclamacoes', 'valor_indenizacao', 'valor_indenizacao DECIMAL(12,2) NULL');
        self::adicionarColuna('reclamacoes', 'atualizado_em', 'atualizado_em DATETIME NULL');
        self::adicionarColuna('quilometragem', 'prestacao_id', 'prestacao_id INT NULL AFTER usuario_id');
        self::adicionarColuna('quilometragem', 'valor', 'valor DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER km_final');
        self::adicionarColuna('quilometragem', 'criado_em', 'criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
        self::adicionarColuna('refeicoes', 'prestacao_id', 'prestacao_id INT NULL AFTER usuario_id');
        self::adicionarColuna('refeicoes', 'criado_em', 'criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');

        if (!self::temTabela('reclamacao_fotos')) {
            Database::executar(
                'CREATE TABLE reclamacao_fotos (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   reclamacao_id INT NOT NULL,
                   arquivo VARCHAR(255) NOT NULL,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   FOREIGN KEY (reclamacao_id) REFERENCES reclamacoes(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
        }
        if (!self::temTabela('documentos')) {
            Database::executar(
                'CREATE TABLE documentos (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   cliente_id INT NOT NULL,
                   usuario_id INT NULL,
                   tipo ENUM("Foto","Laudo","Receita","Contrato","Nota fiscal","PDF","Outro") NOT NULL DEFAULT "Outro",
                   nome VARCHAR(160) NOT NULL,
                   arquivo VARCHAR(255) NOT NULL,
                   mime VARCHAR(100),
                   tamanho INT NOT NULL DEFAULT 0,
                   criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE CASCADE,
                   FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
                 ) ENGINE=InnoDB'
            );
        }

        // Seed leve das categorias de reembolso (só se vazio)
        if ((int) Database::valor('SELECT COUNT(*) FROM categorias_reembolso') === 0) {
            Database::executar(
                "INSERT INTO categorias_reembolso (id, nome, valor_km, teto_refeicao) VALUES
                 (1,'Agrônomo',1.80,60.00),(2,'Extensionista',1.60,50.00),
                 (3,'Vendedor',1.50,45.00),(4,'Gestor',2.00,80.00)"
            );
            Database::executar('UPDATE usuarios SET categoria_reembolso_id = 4 WHERE id IN (2,3)');
            Database::executar('UPDATE usuarios SET categoria_reembolso_id = 1 WHERE id = 4');
            Database::executar('UPDATE usuarios SET categoria_reembolso_id = 3 WHERE id = 5');
        }
    }

    private static function temTabela(string $tabela): bool
    {
        return (bool) Database::valor(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$tabela]
        );
    }

    private static function temColuna(string $tabela, string $coluna): bool
    {
        return (bool) Database::valor(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$tabela, $coluna]
        );
    }

    private static function adicionarColuna(string $tabela, string $coluna, string $ddl): void
    {
        if (!self::temColuna($tabela, $coluna)) {
            Database::executar("ALTER TABLE {$tabela} ADD COLUMN {$ddl}");
        }
    }

    private static function temIndice(string $tabela, string $indice): bool
    {
        return (bool) Database::valor(
            'SELECT 1 FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$tabela, $indice]
        );
    }

    /** Fase 2: pedidos ampliados, estoque, promoções, entregas futuras e pacotes. */
    private static function migrarParaV2(): void
    {
        // Colunas novas em tabelas da Fase 1
        self::adicionarColuna('produtos', 'estoque',
            "estoque DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER preco_referencia");
        self::adicionarColuna('pacotes_agricolas', 'bonificacao_sacas_ha',
            'bonificacao_sacas_ha DECIMAL(8,2) NOT NULL DEFAULT 0');
        self::adicionarColuna('pacotes_agricolas', 'ativo',
            'ativo TINYINT(1) NOT NULL DEFAULT 1');
        self::adicionarColuna('pedidos', 'safra_id', 'safra_id INT NULL AFTER usuario_id');
        self::adicionarColuna('pedidos', 'pacote_id', 'pacote_id INT NULL AFTER tipo');
        self::adicionarColuna('pedidos', 'area_ha', 'area_ha DECIMAL(10,2) NULL AFTER pacote_id');
        self::adicionarColuna('pedidos', 'motivo_pendencia', 'motivo_pendencia VARCHAR(160) NULL AFTER status');
        self::adicionarColuna('pedidos', 'aprovado_por', 'aprovado_por INT NULL AFTER motivo_pendencia');
        self::adicionarColuna('pedidos', 'condicao_pagamento', 'condicao_pagamento VARCHAR(120) NULL');
        self::adicionarColuna('pedidos', 'observacao', 'observacao VARCHAR(255) NULL');
        self::adicionarColuna('pedidos', 'valor_bruto', 'valor_bruto DECIMAL(14,2) NOT NULL DEFAULT 0');
        self::adicionarColuna('pedidos', 'desconto_total', 'desconto_total DECIMAL(14,2) NOT NULL DEFAULT 0');
        self::adicionarColuna('pedidos', 'bonificacao_sacas', 'bonificacao_sacas DECIMAL(10,2) NOT NULL DEFAULT 0');
        self::adicionarColuna('pedidos_itens', 'desconto_pct', 'desconto_pct DECIMAL(5,2) NOT NULL DEFAULT 0');

        // Tabelas novas da Fase 2
        if (!self::temTabela('promocoes')) {
            Database::executar(
                'CREATE TABLE promocoes (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   produto_id INT NOT NULL,
                   descricao VARCHAR(200) NOT NULL,
                   desconto_pct DECIMAL(5,2) NOT NULL,
                   valido_ate DATE NOT NULL,
                   FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB'
            );
        }
        if (!self::temTabela('entregas_futuras')) {
            Database::executar(
                'CREATE TABLE entregas_futuras (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   cliente_id INT NOT NULL,
                   produto_id INT NOT NULL,
                   quantidade_contratada DECIMAL(12,2) NOT NULL,
                   quantidade_retirada DECIMAL(12,2) NOT NULL DEFAULT 0,
                   data_contrato DATE NOT NULL,
                   previsao_entrega DATE,
                   FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE CASCADE,
                   FOREIGN KEY (produto_id) REFERENCES produtos(id)
                 ) ENGINE=InnoDB'
            );
        }
        if (!self::temTabela('pacote_categorias')) {
            Database::executar(
                'CREATE TABLE pacote_categorias (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   pacote_id INT NOT NULL,
                   familia_id INT NOT NULL,
                   desconto_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
                   bonificacao_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
                   obrigatoria TINYINT(1) NOT NULL DEFAULT 0,
                   qtd_minima DECIMAL(12,2) NOT NULL DEFAULT 0,
                   UNIQUE KEY uk_pacote_familia (pacote_id, familia_id),
                   FOREIGN KEY (pacote_id) REFERENCES pacotes_agricolas(id) ON DELETE CASCADE,
                   FOREIGN KEY (familia_id) REFERENCES familias_produto(id)
                 ) ENGINE=InnoDB'
            );
        }
        if (!self::temTabela('pacote_obrigatorios')) {
            Database::executar(
                'CREATE TABLE pacote_obrigatorios (
                   id INT AUTO_INCREMENT PRIMARY KEY,
                   pacote_id INT NOT NULL,
                   produto_id INT NOT NULL,
                   dose_ha DECIMAL(10,3) NOT NULL DEFAULT 0,
                   num_aplicacoes TINYINT NOT NULL DEFAULT 1,
                   qtd_minima DECIMAL(12,2) NOT NULL DEFAULT 0,
                   qtd_maxima DECIMAL(12,2) NOT NULL DEFAULT 0,
                   UNIQUE KEY uk_pacote_produto (pacote_id, produto_id),
                   FOREIGN KEY (pacote_id) REFERENCES pacotes_agricolas(id) ON DELETE CASCADE,
                   FOREIGN KEY (produto_id) REFERENCES produtos(id)
                 ) ENGINE=InnoDB'
            );
        }

        // Seed leve de demonstração (apenas se as tabelas estiverem vazias e o seed base existir)
        $temProdutosSeed = (int) Database::valor('SELECT COUNT(*) FROM produtos WHERE id <= 17');
        if ($temProdutosSeed >= 17) {
            if ((float) Database::valor('SELECT COALESCE(SUM(estoque),0) FROM produtos') == 0.0) {
                Database::executar(
                    'UPDATE produtos SET estoque = CASE id
                       WHEN 1 THEN 850 WHEN 2 THEN 320 WHEN 3 THEN 180 WHEN 4 THEN 240
                       WHEN 5 THEN 4200 WHEN 6 THEN 1500 WHEN 7 THEN 950 WHEN 8 THEN 1200
                       WHEN 9 THEN 400 WHEN 10 THEN 800 WHEN 11 THEN 1100 WHEN 12 THEN 700
                       WHEN 13 THEN 2500 WHEN 14 THEN 300 WHEN 15 THEN 900
                       WHEN 16 THEN 1800 WHEN 17 THEN 1600 ELSE 0 END'
                );
            }
            if ((int) Database::valor('SELECT COUNT(*) FROM promocoes') === 0) {
                Database::executar(
                    "INSERT INTO promocoes (produto_id, descricao, desconto_pct, valido_ate) VALUES
                     (3,'Campanha de fertilizantes — antecipação safra 26/27',6.00,'2026-08-31'),
                     (7,'Programa fungicida antecipado',8.00,'2026-08-15'),
                     (16,'Ração leite — fidelidade inverno',4.00,'2026-08-31')"
                );
            }
            if ((int) Database::valor('SELECT COUNT(*) FROM entregas_futuras') === 0
                && (int) Database::valor('SELECT COUNT(*) FROM clientes WHERE id <= 7') >= 7) {
                Database::executar(
                    "INSERT INTO entregas_futuras (cliente_id, produto_id, quantidade_contratada, quantidade_retirada, data_contrato, previsao_entrega) VALUES
                     (1,3,65,40,'2025-09-22','2026-08-30'),
                     (1,1,320,320,'2025-09-18','2026-09-30'),
                     (2,3,38,20,'2025-09-30','2026-08-20'),
                     (6,3,30,12,'2025-10-12','2026-08-25'),
                     (7,16,650,380,'2026-03-08','2026-10-31')"
                );
            }
            if ((int) Database::valor('SELECT COUNT(*) FROM pacotes_agricolas') === 0) {
                Database::executar(
                    "INSERT INTO pacotes_agricolas (nome, cultura_id, safra_id, vigencia_inicio, vigencia_fim, regiao, campanha, bonificacao_sacas_ha) VALUES
                     ('Pacote Soja Alta Performance 26/27',1,2,'2026-06-01','2026-10-31','Alto Uruguai Catarinense','Campanha Safra 26/27',1.50)"
                );
                $pacoteId = Database::ultimoId();
                Database::executar(
                    "INSERT INTO pacote_categorias (pacote_id, familia_id, desconto_pct, bonificacao_pct, obrigatoria, qtd_minima) VALUES
                     ({$pacoteId},1,5.00,1.00,1,50),({$pacoteId},2,7.00,1.50,1,10),({$pacoteId},3,4.00,0.50,0,0),
                     ({$pacoteId},4,8.00,2.00,1,100),({$pacoteId},5,6.00,1.00,1,30),({$pacoteId},6,3.00,0.50,0,0),
                     ({$pacoteId},7,3.00,0.50,0,0),({$pacoteId},8,2.00,0.00,0,0)"
                );
                Database::executar(
                    "INSERT INTO pacote_obrigatorios (pacote_id, produto_id, dose_ha, num_aplicacoes, qtd_minima, qtd_maxima) VALUES
                     ({$pacoteId},7,0.75,3,100,2000),({$pacoteId},9,0.15,2,20,600),({$pacoteId},1,1.10,1,50,1200)"
                );
            }
        }
    }
}
