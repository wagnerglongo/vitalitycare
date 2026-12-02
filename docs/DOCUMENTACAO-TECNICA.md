# Documentação técnica

Referência para o profissional que for manter ou evoluir o **Controle de Plantões**.
Para instalar, veja o [Guia de instalação](INSTALACAO.md).

---

## 1. Visão geral

- Aplicação web em **PHP 8.1+**, sem framework e sem dependências externas.
- Banco **MySQL/MariaDB** em produção. SQLite só para a demonstração local.
- Interface responsiva, pensada para uso no celular, instalável como atalho (PWA via `manifest.json`).
- Nenhuma chamada a serviços de terceiros: os dados ficam só no banco configurado.

## 2. Estrutura de pastas

```
index.php            roteador: index.php?p=<pagina>, com lista fixa de rotas permitidas
config.example.php   modelo de configuração (copiar para config.php)
manifest.json        configuração do atalho/PWA
.htaccess            bloqueios de pastas e arquivos internos + cabeçalhos de segurança
app/bootstrap.php    configuração, conexão PDO, sessão, CSRF, perfis/permissões, auditoria e utilidades
app/seguranca.php    criptografia de campos, cabeçalhos/HTTPS, sessão por inatividade e trava de login
app/backup.php       backup lógico criptografado e restauração
app/schema.php       criação das tabelas e migrações automáticas
app/consultas.php    consultas compartilhadas (filtros, controle do mês)
app/layout.php       cabeçalho, menus e rodapé
app/Xlsx.php         gerador de planilhas .xlsx (sem biblioteca externa)
app/pages/           uma página por arquivo (ver item 5)
assets/              CSS, JavaScript e ícones
database/seed.php    cria/atualiza as tabelas; com --demo, apaga tudo e cria dados fictícios
database/zerar.php   prepara produção: apaga tudo e cria só o administrador
database/gerar-chave.php   gera a chave de criptografia
database/backup.php / restaurar.php   backup lógico criptografado (--email envia cópia) e restauração
database/testar-backup.php   teste de restauração sem alterar o banco
docs/                esta documentação
```

## 3. Fluxo de uma requisição

1. `index.php` carrega `app/bootstrap.php` (configuração, sessão, funções) e `app/layout.php`.
2. `garantir_banco()` confere a versão do banco e cria/migra as tabelas se necessário.
3. O parâmetro `p` é validado contra a lista de rotas; valor desconhecido vai para `inicio`.
4. A página em `app/pages/<p>.php` chama `exigir('<area>')` ou `exigir_admin()` antes de qualquer ação.
5. Formulários `POST` passam por `eh_post()`, que valida o token CSRF.
6. Toda alteração relevante chama `auditar()`.

## 4. Perfis e permissões

Definidos em `PERFIS` e `PERMISSOES` (`app/bootstrap.php`). O administrador acessa tudo.

| Área | Administrador | Operador | Somente lançamento |
| --- | --- | --- | --- |
| Início (visão geral) | Sim | Sim | Sim |
| Lançar plantão | Sim | Sim | Sim |
| Lista de plantões | Todos | Todos | Só os que ele lançou |
| Controle mensal | Sim | Sim | Sim |
| Pagamentos e ressarcimentos | Sim | Sim | Não |
| Pacientes | Sim | Sim | Sim |
| Colaboradores | Sim | Sim | Sim |
| Exportar Excel | Sim | Sim | Só os próprios lançamentos |
| Minha conta | Sim | Sim | Sim |
| Usuários | Todos | Só cria/edita "Somente lançamento" | Só cria/edita "Somente lançamento" |
| Auditoria | Tudo | Só ações de Operadores | Só ações de "Somente lançamento" |
| Dados e LGPD (backup, cópia completa, anonimização) | Sim | Não | Não |

**Colaboradores** (quem faz os plantões) não têm login: são apenas cadastros com dados de pagamento.

Para criar um perfil novo, inclua-o em `PERFIS` e defina suas áreas em `PERMISSOES`.

## 5. Páginas

| Arquivo | Função |
| --- | --- |
| `login.php` | Login; no primeiro acesso, cria o administrador |
| `sair.php` | Encerra a sessão |
| `inicio.php` | Visão geral: totais do mês, pago × pendente, por colaborador e paciente, evolução de 6 meses |
| `plantao.php` | Lançar/editar plantão (vários dias de uma vez, cadastro rápido de paciente e colaborador, "eu já paguei") e histórico do plantão |
| `plantoes.php` | Lista de lançamentos com filtros |
| `controle.php` | Controle mensal no formato da planilha (um bloco por paciente) |
| `pagamentos.php` | A pagar, filtros, resumo por banco, pagar em lote e ressarcimentos |
| `pacientes.php` | Cadastro de pacientes e valor padrão do plantão |
| `colaboradores.php` | Cadastro de colaboradores e dados bancários/Pix |
| `usuarios.php` | Usuários do sistema e perfis (somente administrador) |
| `auditoria.php` | Histórico de ações (somente administrador) |
| `dados.php` | Situação do backup, cópia completa dos dados e anonimização (somente administrador) |
| `conta.php` | Dados e senha do próprio usuário |
| `exportar.php` | Exportação .xlsx (`tipo=controle` e `tipo=lancamentos`) |

## 6. Banco de dados

Criado e atualizado por `app/schema.php`. A versão atual fica na tabela `sistema` (chave `versao`, valor atual `7`).

| Tabela | Conteúdo | Campos principais |
| --- | --- | --- |
| `sistema` | Controle interno | `chave`, `valor` |
| `usuarios` | Quem acessa o sistema | `nome`, `email` (único), `senha_hash`, `perfil`, `ativo`, dados bancários/Pix |
| `colaboradores` | Quem faz os plantões (sem login) | `nome`, `pix`, `banco`, `agencia`, `conta`, `observacao`, `ativo` |
| `pacientes` | Pacientes atendidos | `nome`, `valor_plantao` (diurno), `valor_noturno`, `valor_meio_diurno`, `valor_meio_noturno` (vazio = regra), `horas_padrao` (duração do plantão, padrão 12h), `observacao`, `ativo` |
| `categorias` | Plantões e convênios (v8) | `nome`, `tipo` (`plantao`/`convenio`), `dia_fechamento` (20 = do dia 21 ao 20; vazio = mês inteiro), `repasse_partes`/`repasse_de` (ex.: 2 de 3), `valor_avaliacao`, `ativo` |
| `plantoes` | Cada lançamento | `paciente_id`, `colaborador_id`, `categoria_id`, `valor_bruto` (convênio), `data` (mês de referência), `quantidade`, `valor_unitario`, `valor` (total), `valor`, `valor_padrao`, `pago`/`pago_em`/`pago_por`, `adiantado_por`, `ressarcido`/`ressarcido_em`/`ressarcido_por`, `criado_por`/`criado_em`, `editado_por`/`editado_em` |
| `tentativas_login` | Tentativas de login erradas (trava por IP/e-mail) | `ip`, `email`, `criado_em` |
| `auditoria` | Histórico de ações | `usuario_id`, `acao`, `entidade`, `entidade_id`, `descricao`, `ip`, `criado_em` |

Observações:

- **Lançamento (VitalityCare):** cada lançamento tem quantidade de plantões × valor unitário = `valor` (total). Não há dia nem turno: `data` guarda o mês de referência (no mês atual, a data do lançamento; em mês anterior, o último dia daquele mês). `valor_padrao` = valor do paciente × quantidade, usado para destacar valores diferentes. As colunas `turno`, `horas` e os valores por turno do paciente ficam no banco, mas não são usados.
- **Categorias e convênios (v8):** a categoria 1 é "Plantões" (regra acima) e a 2 é "Bensaude" (criadas automaticamente). Pacientes têm `categoria_id`. No convênio, o lançamento informa mês de fechamento, profissional, paciente, tipo (`turno` = `S` sessão ou `A` avaliação), quantidade e o valor total do analítico (`valor_bruto`). O sistema grava `valor_unitario` = bruto ÷ quantidade e `valor` = parte do profissional (bruto × partes ÷ de, ex.: 2/3), que é o que Pagamentos paga. `data` = último dia do período de fechamento (ex.: 20/11). Cobertura: no lançamento novo de sessão, as sessões cobertas viram outra linha para quem cobriu (quantidade × unitário) e o restante fica com o profissional do paciente. A tela **Fechamento convênio** (`p=fechamento`) monta a planilha por profissional: avaliações, sessões por paciente, total, parte da empresa e parte do profissional. O Controle mensal mostra só as categorias de plantão. Categorias novas (outros convênios) são cadastradas pelo administrador em **Categorias**.
- **`valor_padrao`** guarda o valor do paciente no momento do lançamento. Assim, mudar o valor do paciente não altera nem marca como fora do padrão os plantões antigos.
- **Ressarcimento**: quando um usuário paga o colaborador do próprio bolso, o plantão fica `pago = 1` com `adiantado_por` = id do usuário, e entra na lista de ressarcimentos até `ressarcido = 1`.
- **Campos criptografados** (lista em `CAMPOS_CIFRADOS`, `app/seguranca.php`): `pix`, `agencia`, `conta` e `observacao`. São gravados com `cifrar()` e lidos já descriptografados: a conexão usa a classe `StatementSeguro`, que abre automaticamente qualquer valor com o prefixo `enc:v1:`. Ao criar um campo sensível novo, grave com `cifrar()` e inclua-o em `CAMPOS_CIFRADOS`. Não use esses campos em `WHERE`, `ORDER BY` ou `GROUP BY`.
- Índices: `plantoes(data)`, `plantoes(colaborador_id)`, `plantoes(criado_por)` e `auditoria(criado_em)`.
- Usuários, pacientes e colaboradores não são apagados pela interface: são desativados (`ativo = 0`), para preservar o histórico. Plantões podem ser excluídos, e a exclusão fica registrada na auditoria.

### Migrações

Para alterar o banco em uma nova versão:

1. Aumente `VERSAO_BANCO` em `app/schema.php`.
2. Inclua o `CREATE`/`ALTER` necessário em `garantir_banco()` (ou em uma função de migração, como `migrar_da_versao_1()`), compatível com MySQL e SQLite.
3. O banco é migrado no primeiro acesso após a atualização. Faça backup antes.

## 7. Auditoria

A função `auditar($acao, $entidade, $entidadeId, $descricao)` grava quem fez, o quê, quando e de qual IP.

São registrados: entradas no sistema, lançamentos, edições de plantão (com o que mudou), exclusões, pagamentos, estornos de pagamento, ressarcimentos e criação/edição de usuários, pacientes e colaboradores.

O administrador consulta tudo em **Auditoria**. O histórico de cada plantão também aparece na tela do plantão.
O sistema não oferece opção de apagar registros de auditoria pela interface.

## 8. Segurança implementada

| Medida | Onde |
| --- | --- |
| Senhas com `password_hash` / `password_verify` (bcrypt) | `login.php`, `usuarios.php`, `conta.php` |
| Consultas preparadas (PDO), sem SQL montado com dados do usuário | função `q()` em `bootstrap.php` |
| Token CSRF em todos os formulários | `csrf()` / `conferir_csrf()` |
| Saída escapada contra XSS | função `e()` |
| Sessão com cookie `HttpOnly`, `SameSite=Lax` e `Secure` sob HTTPS; ID regenerado no login | `bootstrap.php`, `login.php` |
| Controle de acesso por perfil em todas as páginas | `exigir()`, `exigir_admin()` |
| Atraso progressivo após 5 tentativas de login erradas na mesma sessão | `login.php` |
| Bloqueio de pastas internas, `config.php` e listagem de diretórios | `.htaccess` |
| Cabeçalhos `X-Content-Type-Options`, `X-Frame-Options` e `Referrer-Policy` | `.htaccess` |
| Rotas restritas a uma lista fixa | `index.php` |

Mais detalhes e recomendações em [Segurança e LGPD](SEGURANCA-E-LGPD.md).

## 9. Ambiente de desenvolvimento

```bash
php database/seed.php --demo   # banco SQLite com dados fictícios
php -S localhost:8000          # http://localhost:8000
```

Ou com Docker: `docker compose up -d` e `docker compose exec app php database/seed.php --demo` (http://localhost:8080).

Usuários de demonstração (senha `demo1234`): `admin@demo.com`, `recepcao@demo.com` e `lancamento@demo.com`.

## Importação da Folha Equipe Multi (.xlsx)

`app/importar_folha.php` lê a planilha sem bibliotecas externas (ZipArchive + XML; a extensão zip do PHP precisa estar ativa).
Cada aba vira uma categoria (as que já existem pelo nome, como Bensaude, são reaproveitadas; as novas entram como plantão,
quantidade × valor unitário, 100% para o colaborador). Cada bloco "PACIENTE:" vira um paciente da categoria, com o serviço
(cidade, escala) na observação. Cada linha vira um colaborador: nome sem a especialidade, especialidade na observação,
banco padronizado (ex.: BRASIL → Banco do Brasil), agência, conta (C/C → corrente, poupança → poupança) e Pix. O CPF não é importado.
Quem já existe com o mesmo nome não é duplicado; só os dados bancários vazios são completados.

Opcionalmente lança os valores de um mês (uma linha da folha = um lançamento). Quando o total da linha não bate com
quantidade × unitário, vale o total da folha e a linha aparece em "Conferir". Abas de convênio com fechamento próprio
(Bensaude) não recebem valores.

- Pela tela: Dados e LGPD → Importar folha (administrador), com prévia antes de gravar.
- Pelo terminal: `php database/importar-folha.php FOLHA.xlsx` (prévia), `--gravar`, `--gravar --lancar=2026-11`.

## Fechamentos da clínica (v9)

Criados automaticamente (pelo nome, só se não existirem), todos com mês fechado (dia 1 ao último dia):

| Categoria | Profissional recebe | Lançamento |
|---|---|---|
| Fisio particular | 2/3 | pacote (valor cheio) ou sessão avulsa pela tabela; avaliação R$ 55 |
| Pilates particular | 1/2 | pacote pela tabela (1x a 4x/semana) |
| Pilates TotalPass | 1/2 | quantidade de aulas × valor fixo por aula (`categorias.valor_aula`, R$ 26,17) |

- `tabela_valores` (categoria, nome, valor, `por_sessao`): preenche o valor no lançamento; "por sessão" multiplica
  pela quantidade, senão é valor de pacote. O valor continua editável (reajustes, mês reduzido, começo no meio do mês).
  O nome do item escolhido vai para a observação do lançamento. Editável em Categorias.
- Substituição: mesma cobertura do Bensaude (pacote ÷ quantidade = unitário; quem cobriu recebe as dele).
- **Folha por profissional** (`p=folha`): para o mês escolhido, soma a parte de cada profissional em todos os convênios,
  cada um no seu período (Bensaude 21 a 20, os outros o mês inteiro). É o valor final que a clínica paga.

## Importar TotalPass

`p=totalpass` (botão "Importar planilha do TotalPass" na aba do TotalPass). Lê a planilha de Tokens (.xlsx) baixada do
site do TotalPass (30, 60 ou 90 dias), usa só os check-ins do mês escolhido (coluna "Validado em"; ignora cancelados/estornos),
conta as aulas por aluno (coluna "Colaborador" do TotalPass = aluno) e mostra uma tabela para distribuir entre até dois
profissionais por aluno ("profissional para todos" + ajuste). Ao gravar, cria os alunos que faltam como pacientes da categoria
e um lançamento por aluno × profissional (quantidade × valor por aula da categoria). Avisa se o mês já tem lançamentos.
