<?php

namespace App\Core;

/**
 * Recuperação de acesso por quem administra o servidor (sem e-mail/SMTP).
 *
 * Defina no serviço da aplicação (Railway → Variables):
 *   RESET_SENHA_EMAIL  e-mail do usuário, ou "admin" para o 1º Administrador ativo
 *   RESET_SENHA_NOVA   senha temporária (mínimo 8 caracteres)
 * No próximo acesso ao app a senha é trocada UMA vez (marca em `configuracoes`),
 * o usuário é obrigado a definir a própria senha no primeiro login, o bloqueio
 * de tentativas é limpo e as sessões lembradas caem. Depois, APAGUE as variáveis.
 * Só quem já controla o servidor consegue usar — não abre porta nova.
 */
class RecuperacaoAcesso
{
    public static function aplicar(): void
    {
        $email = trim((string) getenv('RESET_SENHA_EMAIL'));
        $senha = (string) getenv('RESET_SENHA_NOVA');
        if ($email === '' || $senha === '') {
            return; // caminho normal: nenhuma consulta
        }
        try {
            $marca = hash('sha256', mb_strtolower($email) . '|' . $senha);
            if (Database::valor("SELECT valor FROM configuracoes WHERE chave = 'reset_senha_marca'") === $marca) {
                return; // este pedido já foi aplicado
            }
            if (mb_strlen($senha) < 8) {
                error_log('[CRM] RESET_SENHA_NOVA ignorada: mínimo de 8 caracteres.');
                return;
            }
            $u = mb_strtolower($email) === 'admin'
                ? Database::um("SELECT id, email FROM usuarios WHERE perfil = 'Administrador' AND ativo = 1 ORDER BY id LIMIT 1")
                : Database::um('SELECT id, email FROM usuarios WHERE LOWER(email) = ?', [mb_strtolower($email)]);
            if (!$u) {
                error_log('[CRM] RESET_SENHA_EMAIL: usuário não encontrado. Use "admin" para o 1º Administrador ativo.');
            } else {
                Database::executar('UPDATE usuarios SET senha_hash = ?, trocar_senha = 1, ativo = 1 WHERE id = ?',
                    [password_hash($senha, PASSWORD_DEFAULT), (int) $u['id']]);
                Database::executar('DELETE FROM login_tentativas WHERE chave = ?', [mb_strtolower($u['email'])]);
                Database::executar('DELETE FROM sessoes_persistentes WHERE usuario_id = ?', [(int) $u['id']]);
                auditar('reset_senha', 'usuario', (int) $u['id'], 'senha temporária definida pelas variáveis do servidor');
                error_log('[CRM] Senha temporária aplicada ao usuário ' . $u['email'] . ' — apague RESET_SENHA_EMAIL/RESET_SENHA_NOVA.');
            }
            Database::executar(
                "INSERT INTO configuracoes (chave, valor) VALUES ('reset_senha_marca', ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)",
                [$marca]
            );
        } catch (\Throwable $e) {
            error_log('[CRM] Recuperação de acesso falhou: ' . $e->getMessage());
        }
    }
}
