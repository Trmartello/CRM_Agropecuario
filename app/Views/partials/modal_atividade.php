<?php use App\Services\AtividadeCampoService; ?>
<!-- Modal: linha do tempo de atividades do talhão (v52) — conteúdo montado pelo objeto Atividades (app.js),
     com a internet pelo servidor e sem sinal pela carteira salva no aparelho -->
<div class="modal fade" id="modalAtividades" tabindex="-1">
  <div class="modal-dialog modal-dialog-scrollable modal-fullscreen-sm-down">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-list-check me-2 text-success"></i>Atividades de campo</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3 d-none" id="atividadesEscolha">
          <label class="form-label" for="atividadesTalhao">Talhão</label>
          <select class="form-select" id="atividadesTalhao" onchange="Atividades.abrir(Number(this.value))"></select>
        </div>
        <div id="atividadesCabecalho" class="mb-2"></div>
        <button type="button" class="btn btn-success btn-lg w-100 mb-3 d-none" id="btnNovaAtividade" onclick="Atividades.nova()"><i class="bi bi-plus-lg me-1"></i>Registrar atividade</button>
        <div id="atividadesLista"></div>
      </div>
    </div>
  </div>
</div>

<!-- Modal: registrar/editar atividade -->
<div class="modal fade" id="modalAtividade" tabindex="-1">
  <div class="modal-dialog modal-dialog-scrollable modal-fullscreen-sm-down">
    <form class="modal-content" id="formAtividade" onsubmit="return Atividades.salvar(event)">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-list-check me-2 text-success"></i><span id="atividadeTitulo">Registrar atividade</span></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="id"><input type="hidden" name="talhao_id"><input type="hidden" name="uuid">
        <div class="small text-muted mb-2" id="atividadeTalhaoNome"></div>
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label" for="atividadeTipo">O que foi feito *</label>
            <select name="tipo" id="atividadeTipo" class="form-select" required onchange="Atividades.tipoMudou()">
              <option value="">Escolha…</option>
              <?php foreach (AtividadeCampoService::TIPOS as $k => $t): ?>
                <option value="<?= $k ?>" data-familia="<?= e($t['familia'] ?? '') ?>" data-produto="<?= $t['produto'] ? 1 : 0 ?>" data-unidade="<?= e($t['unidade']) ?>"><?= e($t['rotulo']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-6">
            <label class="form-label" for="atividadeData">Data *</label>
            <input type="date" name="data_atividade" id="atividadeData" class="form-control" required>
          </div>
          <div class="col-6">
            <label class="form-label" for="atividadeArea">Área (ha)</label>
            <input name="area_ha" id="atividadeArea" class="form-control" inputmode="decimal" oninput="Atividades.totais()">
          </div>
          <div class="col-12">
            <div class="d-flex justify-content-between align-items-center mb-1">
              <span class="form-label mb-0" id="atividadeProdutosRotulo">Produtos *</span>
              <button type="button" class="btn btn-sm btn-outline-success" onclick="Atividades.addProduto()"><i class="bi bi-plus-lg me-1"></i>Outro produto</button>
            </div>
            <div id="atividadeProdutos"></div>
          </div>
          <div class="col-md-7">
            <label class="form-label" for="atividadeAlvo">Alvo <span class="text-muted small">(opcional)</span></label>
            <input name="alvo" id="atividadeAlvo" class="form-control" maxlength="160" placeholder="Ex.: ferrugem, percevejo, buva">
          </div>
          <div class="col-md-5">
            <label class="form-label" for="atividadeSafra">Safra</label>
            <?= select_safra('safra', 'atividadeSafra') ?>
          </div>
          <div class="col-12">
            <label class="form-label" for="atividadeObs">Observação <span class="text-muted small">(opcional)</span></label>
            <div class="campo-voz"><textarea name="observacao" id="atividadeObs" rows="1" maxlength="1000" class="form-control auto-crescer" oninput="App.autoCrescer(this)"></textarea><button type="button" class="btn-voz" title="Ditar por voz" aria-label="Ditar por voz"><i class="bi bi-mic-fill"></i></button></div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-danger me-auto d-none" id="btnExcluirAtividade" onclick="Atividades.excluir()"><i class="bi bi-trash me-1"></i>Excluir</button>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button class="btn btn-success"><i class="bi bi-check-lg me-1"></i>Salvar</button>
      </div>
    </form>
  </div>
</div>

<!-- Sugestões de produto por família (o nome também pode ser digitado livremente) -->
<datalist id="dlProdutosCampo"></datalist>
<script>
window.PRODUTOS_CAMPO = <?= json_encode($produtosCampo ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
window.UNIDADES_DOSE = <?= json_encode(AtividadeCampoService::UNIDADES) ?>;
</script>
