<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Permissoes;
use App\Services\AtividadeCampoService;
use App\Services\FenologiaService;

/** Atividades de campo por talhão (schema v52): listar, registrar/editar e excluir. */
class AtividadesController
{
    public function listar(): void
    {
        Permissoes::exigirInterno();
        $t = $this->talhaoDaCarteira((int) ($_GET['talhao_id'] ?? 0));
        $pa = FenologiaService::plantioAtivo((int) $t['id']);
        json_ok([
            'talhao' => [
                'id' => (int) $t['id'], 'nome' => $t['nome'], 'propriedade' => $t['propriedade'], 'produtor' => $t['produtor'],
                'area_ha' => (float) $t['area_ha'], 'area_max' => AtividadeCampoService::areaMaxima($t), 'cultura' => $pa['cultura'] ?? $t['cultura'],
                'cultivar' => ($pa['cultivar'] ?? null) ?: $t['cultivar'], 'safra' => ($pa['safra'] ?? null) ?: $t['safra'],
            ],
            'atividades' => array_map(
                fn ($a) => $a + ['editavel' => $a['id'] > 0 && $this->podeAlterar($a)],
                AtividadeCampoService::doTalhao((int) $t['id'])
            ),
        ]);
    }

    public function salvar(): void
    {
        Permissoes::exigirInterno();
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            // O talhão de uma atividade existente vem do banco, nunca do formulário
            $talhaoId = (int) $this->atividadeAlteravel($id)['talhao_id'];
        } else {
            $talhaoId = (int) ($_POST['talhao_id'] ?? 0);
        }
        $talhao = $this->talhaoDaCarteira($talhaoId);
        sync_iniciar($_POST['uuid_offline'] ?? null);
        try {
            $r = AtividadeCampoService::salvar($talhao, $_POST, Auth::id());
        } catch (\InvalidArgumentException $e) {
            json_erro($e->getMessage());
        }
        if (!$r['duplicado']) {
            auditar($id > 0 ? 'editar' : 'criar', 'atividade_campo', $r['id'],
                AtividadeCampoService::rotulo((string) ($_POST['tipo'] ?? '')) . ' · talhão #' . $talhaoId);
        }
        sync_confirmar($_POST['uuid_offline'] ?? null);
        json_ok($r);
    }

    public function excluir(): void
    {
        Permissoes::exigirInterno();
        $id = (int) ($_POST['id'] ?? 0);
        $a = $this->atividadeAlteravel($id);
        Database::executar('DELETE FROM atividades_campo WHERE id = ?', [$id]); // produtos em cascata
        auditar('excluir', 'atividade_campo', $id,
            AtividadeCampoService::rotulo($a['tipo']) . ' de ' . data_br($a['data_atividade']) . ' · talhão #' . (int) $a['talhao_id']);
        json_ok();
    }

    /** Quem lançou corrige o próprio registro; gestores corrigem qualquer um. */
    private function podeAlterar(array $a): bool
    {
        return Permissoes::ehGestor() || (int) $a['usuario_id'] === (int) Auth::id();
    }

    private function atividadeAlteravel(int $id): array
    {
        $a = Database::um('SELECT * FROM atividades_campo WHERE id = ?', [$id]);
        if (!$a) {
            json_erro('Atividade não encontrada.', 404);
        }
        $this->talhaoDaCarteira((int) $a['talhao_id']);
        if (!$this->podeAlterar($a)) {
            json_erro('Só quem lançou a atividade ou um gestor pode alterá-la.');
        }
        return $a;
    }

    private function talhaoDaCarteira(int $talhaoId): array
    {
        [$filtro, $params] = Permissoes::filtroCarteira();
        $t = Database::um(
            "SELECT t.*, pr.nome AS propriedade, c.nome AS produtor, cu.nome AS cultura FROM talhoes t
               JOIN propriedades pr ON pr.id = t.propriedade_id
               JOIN clientes c ON c.id = pr.cliente_id
               LEFT JOIN culturas cu ON cu.id = t.cultura_id
              WHERE t.id = ? AND {$filtro}",
            array_merge([$talhaoId], $params)
        );
        if (!$t) {
            json_erro('Talhão não encontrado na sua carteira.', 404);
        }
        return $t;
    }
}
