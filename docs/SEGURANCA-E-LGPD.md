# Segurança e LGPD

Este documento resume as proteções que o **Controle de Plantões** tem e o que fica a cargo de quem instala e opera o sistema.
Ele serve de apoio para a equipe de TI e para o encarregado de dados (DPO) da empresa.

---

## 1. Dados pessoais tratados pelo sistema

| Titulares | Dados | Observação |
| --- | --- | --- |
| Pacientes | Nome, valor do plantão, observações e datas/turnos atendidos | O vínculo com atendimento pode ser considerado **dado pessoal sensível** (saúde), art. 5º, II, da LGPD |
| Colaboradores | Nome, Pix, banco, agência, conta e observações | Dados financeiros |
| Usuários do sistema | Nome, e-mail, senha (criptografada), perfil, dados bancários/Pix opcionais | — |
| Registros de auditoria | Usuário, ação, data/hora e endereço IP | Registros de acesso |

Recomendação: use o campo **observação** só para o necessário à operação. Evite registrar ali diagnósticos ou outras informações de saúde.

## 2. Papéis na LGPD

- A **empresa que usa o sistema** é a **controladora** dos dados: decide o que é cadastrado, quem acessa e por quanto tempo os dados ficam guardados.
- Com o sistema instalado na infraestrutura da empresa, o **desenvolvedor não tem acesso** ao servidor nem ao banco de dados.
- Se, no futuro, a empresa der acesso ao ambiente a um profissional ou fornecedor (para suporte, hospedagem ou manutenção), esse acesso deve ser formalizado em contrato, com cláusulas de confidencialidade e de tratamento de dados.

## 3. Proteções implementadas no sistema

- **Criptografia dos dados sensíveis no banco**: chave Pix, agência e conta (colaboradores e usuários) e as observações de pacientes, colaboradores e plantões são gravadas criptografadas (XSalsa20-Poly1305, libsodium). Quem obtiver uma cópia do banco sem a chave não consegue ler esses campos. Nomes, datas e valores ficam em texto para permitir busca, ordenação e relatórios.
- **Backups criptografados**, gerados pelo próprio sistema ([Backup e restauração](BACKUP-E-RESTAURACAO.md)).
- **Trava de login**: após 5 tentativas erradas para o mesmo e-mail ou 10 do mesmo IP em 15 minutos, o login fica bloqueado por 15 minutos. As tentativas erradas ficam na Auditoria.
- **Sessão expira por inatividade** (padrão 12 horas, configurável).
- **HTTPS forçado** e cabeçalhos de segurança: HSTS, Content-Security-Policy restrita (só scripts do próprio sistema), proteção contra clickjacking e MIME sniffing.
- **Login individual** com senha mínima de 8 caracteres, guardada com `password_hash` (bcrypt). Nem o administrador consegue ver a senha de outro usuário.
- **Perfis de acesso** (Administrador, Operador e Somente lançamento): cada usuário vê apenas o que o perfil permite.
- **Auditoria**: registro de quem entrou, lançou, editou (com o que mudou), excluiu, pagou e ressarciu, com data, hora e IP. Os registros não podem ser apagados pela interface.
- **Proteção contra ataques comuns em aplicações web**: injeção de SQL (consultas preparadas), XSS (saída escapada), CSRF (token nos formulários), sequestro de sessão (cookie `HttpOnly`/`SameSite`, `Secure` sob HTTPS e troca do ID de sessão no login).
- **Bloqueio de arquivos internos** e da listagem de pastas pelo servidor web.
- **Nenhum envio de dados a terceiros**: o sistema não usa APIs, serviços de análise, anúncios nem bibliotecas carregadas de servidores externos.
- **Página Dados e LGPD** (somente administrador): mostra se o backup está em dia, baixa a **cópia completa dos dados** (portabilidade) e **anonimiza** pacientes ou colaboradores que pedirem a eliminação dos seus dados. A anonimização troca o nome por um código, apaga dados bancários e observações, tira o nome do histórico da auditoria e mantém os plantões e valores para fins financeiros. Tudo fica registrado na Auditoria.
- **Modo manutenção** (`manutencao => true` no `config.php`) para atualizações programadas.
- **Desativação em vez de exclusão** de usuários, pacientes e colaboradores, preservando o histórico.

Essas medidas seguem boas práticas atuais de desenvolvimento web. Nenhum sistema é imune a falhas, e a segurança final depende também do ambiente onde ele roda (item 4).

## 4. Responsabilidades de quem instala e opera

A maior parte da segurança de um sistema web depende do ambiente. Recomendamos:

**Servidor e rede**
- HTTPS obrigatório, com certificado válido.
- Sistema operacional, servidor web, PHP e MySQL sempre atualizados.
- MySQL sem acesso pela internet; usuário de banco exclusivo do sistema e com senha forte.
- Firewall liberando só as portas necessárias (443/80).
- Se o servidor for interno, acesso externo só por VPN.

**Acessos**
- Um login por pessoa, nunca compartilhado.
- Perfil mínimo necessário para cada função.
- Desativar imediatamente o usuário de quem sair da empresa.
- Senhas fortes e diferentes das usadas em outros serviços.
- Revisar periodicamente a lista de usuários e a **Auditoria**.

**Dados**
- Backup diário, com cópia fora do servidor, criptografada e com restauração testada ([Backup e restauração](BACKUP-E-RESTAURACAO.md)).
- Controlar o destino das planilhas exportadas: elas saem do sistema com dados pessoais.
- Definir por quanto tempo os dados serão guardados e eliminar o que não for mais necessário.

**Incidentes**
- Em caso de suspeita de acesso indevido: troque as senhas do banco e dos usuários, revise a Auditoria e os logs do servidor e avalie a comunicação à ANPD e aos titulares (art. 48 da LGPD).

## 5. Melhorias de segurança possíveis

Itens que podem ser incluídos em evoluções futuras, conforme a política da empresa:

- autenticação em dois fatores;
- exigência de troca periódica de senha;
- criptografia também dos nomes de pacientes (exige mudar a forma de busca e ordenação).
