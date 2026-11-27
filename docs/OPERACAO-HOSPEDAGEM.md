# Operação da hospedagem (WGL Software)

Rotina para cumprir o **Contrato de Hospedagem, Manutenção e Tratamento de Dados**.
Cada item aponta a cláusula do contrato e como o sistema ou a rotina atende.

---

## 1. Implantação (uma vez)

1. Banco MySQL **exclusivo** do cliente, com usuário e senha fortes e exclusivos (cl. 5.1.7).
2. Conferir no hPanel que o servidor fica em **datacenter no Brasil** (cl. 1.1 e 4.3).
3. Ativar **verificação em duas etapas** na conta da Hostinger e no GitHub (cl. 5.1.8).
4. `php database/gerar-chave.php` → colar em `config.php` e **guardar a chave no gerenciador de senhas**, separada dos backups (cl. 5.1.3).
5. `config.php`: `driver => 'mysql'`, `forcar_https => true`, `backup_dir` fora da pasta pública, `backup_email` (caixa exclusiva para backups).
6. Ativar o SSL no hPanel (cl. 5.1.4).
7. `php database/zerar.php --admin-email=... --admin-nome="..." --confirmo` e passar a senha temporária ao cliente por um canal seguro, pedindo que troque no primeiro acesso.
8. Cron Jobs no hPanel:

| Frequência | Comando | Contrato |
| --- | --- | --- |
| Diário, 3h | `/usr/bin/php .../database/backup.php` | cl. 1.1(3), 5.1.2 |
| Semanal, domingo 4h | `/usr/bin/php .../database/backup.php --email` | cópia fora do servidor, cl. 5.1.2 |
| Mensal, dia 1, 5h | `/usr/bin/php .../database/testar-backup.php` | teste de restauração, cl. 5.1.2 |

## 2. Rotina

| Quando | O quê |
| --- | --- |
| Toda semana | Conferir se chegou o e-mail do backup e abrir **Dados e LGPD** (backup "Em dia") |
| Todo mês | Conferir o teste de restauração na **Auditoria** (ação "testou") e olhar tentativas de login com falha |
| Todo trimestre | Restauração completa em um banco separado (cl. 5.1.2) |
| A cada atualização | Backup antes, `manutencao => true` se houver indisponibilidade, aviso prévio ao cliente (cl. 3.3) |

## 3. Pedidos do cliente

| Pedido | Prazo | Como |
| --- | --- | --- |
| Erro no sistema | Resposta em 1 dia útil (cl. 3.1) | Corrigir, publicar e avisar |
| Sistema fora do ar | Atendimento imediato, sempre que possível (cl. 3.2) | Verificar hospedagem e logs |
| Cópia completa dos dados | 3 dias úteis (cl. 6.2) | O próprio cliente baixa em **Dados e LGPD**; ou enviar o backup + chave por canal seguro |
| Titular pede eliminação | Apoiar o cliente (cl. 4.2.6) | O administrador do cliente usa **Anonimizar** em Dados e LGPD |

## 4. Incidente de segurança (cl. 4.2.5)

1. Conter: trocar a senha do banco, a senha da Hostinger e, se necessário, colocar `manutencao => true`.
2. Levantar: Auditoria, tentativas de login e logs da hospedagem. O que aconteceu, quando, quais dados podem ter sido afetados.
3. **Avisar o cliente por escrito em até 48 horas** após tomar conhecimento.
4. Ajudar o cliente nas comunicações à ANPD e aos titulares, se forem necessárias.
5. Registrar o ocorrido e as medidas tomadas.

## 5. Fim do contrato (cl. 9.4)

1. Em até 5 dias úteis: gerar backup, entregar backup + chave + instruções (este repositório tem a documentação) ao cliente.
2. Manter o sistema acessível por até 30 dias para a migração.
3. Depois da confirmação do cliente: apagar banco, arquivos, backups e e-mails de backup, e enviar confirmação por escrito.
