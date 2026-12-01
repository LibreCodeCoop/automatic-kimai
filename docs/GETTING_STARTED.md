# Guia de início — Automatic Kimai

O Automatic Kimai compara sinais de atividade com registros existentes na sua
conta Kimai. Ele **não** transforma automaticamente todo o tempo com uma janela
aberta ou compromisso na agenda em horas trabalhadas.

Este guia serve a qualquer pessoa ou organização que utilize Kimai.
O código está em fase alpha: ainda não existe um instalador final homologado
para todos os sistemas operacionais.

## Antes de começar

1. Prepare o aplicativo localmente conforme as instruções de
   [desenvolvimento](DEVELOPMENT.md), ou utilize uma instalação distribuída
   e validada pela pessoa responsável pelo seu ambiente.
2. Caso queira analisar atividade de tela, instale o
   [ActivityWatch](https://activitywatch.net/downloads/) e confirme seu serviço
   no próprio computador em http://127.0.0.1:5600.
3. Acesse a sua instância Kimai por HTTPS e gere um token individual de API.
   Não compartilhe tokens, senhas, logs privados ou capturas com credenciais.

## Monitoramento no aplicativo desktop

Ao abrir o Automatic Kimai, consulte o estado real do ActivityWatch em
**Fontes de dados** ou na bandeja do sistema. A configuração inicial oferece
abrir a instalação existente ou instalar com a sua autorização (WinGet no
Windows, Homebrew quando disponível no macOS). No Linux e quando não houver
gerenciador disponível, o aplicativo abre a página oficial de downloads.
Configure também o início automático do ActivityWatch seguindo as instruções
da própria ferramenta. Os coletores de janela e inatividade precisam estar
respondendo; a extensão de navegador continua opcional.

O ícone da bandeja permite abrir a janela, consultar a última análise,
atualizar, pausar e encerrar. Fechar a janela oculta a interface quando a
bandeja é criada com sucesso. Use o atalho do aplicativo para reabri-la caso
o ambiente gráfico não exiba a bandeja. Ative **Iniciar Automatic Kimai com
o sistema** se desejar iniciar no login. O ActivityWatch é independente:
pausar ou encerrar o Automatic Kimai não interrompe sua coleta.

O desktop verifica o estado dos coletores a cada minuto, atualiza a análise
aproximadamente a cada 30 minutos e consulta o Telegram autorizado a cada
5 minutos. A análise periódica é somente leitura; não publica horas
automaticamente. No Linux, temporizadores e serviços ativos conhecidos do systemd têm
precedência por tarefa: um agendamento de análise não desativa a coleta
do Telegram, nem vice-versa. O áudio e o publicador de aprovações não
substituem essas tarefas. Os ciclos PHP compartilham bloqueios locais por
tarefa para evitar concorrência. Pause ou encerre os serviços externos
no gerenciador do sistema se necessário. O coletor de metadados de áudio PipeWire continua separado.

A coleta do Telegram grava histórico, progresso e cursor juntos em um
snapshot local. As cópias compatíveis são atualizadas após o snapshot.
Se uma interrupção deixar a projeção incompleta, a próxima versão não
republica dados cuja autorização não possa comprovar: descarta o cache
ambíguo e inicia uma nova coleta. Uma projeção já concluída é preservada.
O histórico de horas no Kimai não é alterado por essa recuperação.

Alterações reais de consentimento, conta ou seleção invalidam as coletas
em andamento e retiram o cache anterior, inclusive arquivos de versões
legadas. Uma gravação de configurações rejeitada conserva a autorização
e o snapshot anteriores. Arquivos temporários abandonados da coleta
são removidos na recuperação ou na desconexão.

Ao desconectar o Telegram, a coleta local deve estar desativada antes
da revogação da sessão remota. Se a desativação não puder ser confirmada,
a desconexão remota não será iniciada; tente novamente. Uma falha apenas
na limpeza do cache, após a desativação, não impede a tentativa de
revogação da sessão remota. Se a desconexão não terminar, verifique
tanto a sessão quanto a coleta local e tente novamente.
Se o cache estiver ocupado ao finalizar a análise, o relatório do ciclo
será salvo sem o contexto do Telegram, com a indicação de que a fonte
precisa de nova coleta. Não são perdidos os resultados de gravações no Kimai
já confirmadas naquele ciclo.

Antes de retornar a uma versão anterior, encerre a versão atual normalmente.
Se houve interrupção, abra a versão atual novamente para concluir a
recuperação antes do rollback. Se a bandeja ou a tela de fontes informar
**Telegram: falha na recuperação local**, não prossiga com o rollback.
O monitoramento tenta recuperar novamente a cada ciclo; a análise de
outras fontes continua disponível. Para verificar explicitamente antes
do rollback, encerre os processos concorrentes e execute no runtime e
diretório de dados da instalação atual:

```sh
php artisan automatic-kimai:desktop-monitor recover-telegram
```

Prossiga somente se o comando retornar código zero e
`TELEGRAM_RECOVERY_OK`. Se falhar, mantenha a versão atual e corrija
o armazenamento ou a recuperação local antes de retornar à anterior.
Versões antigas não registram todas as
transições de consentimento: se uma versão antiga desativar e reativar
a mesma seleção sem deixar nenhuma alteração observável, a versão nova
não consegue distinguir essa operação de uma configuração intacta.
Não execute versões diferentes simultaneamente no mesmo diretório de dados.


## Conectar sua conta Kimai

Na tela **Conta Kimai**, informe a URL HTTPS, o token e o fuso horário.
Escolha cliente, projeto e atividade usando o catálogo retornado pela sua
própria instância. Salve e confirme a conexão.

## Autorizar fontes de dados

Em **Fontes de dados**, cada integração é opcional e precisa de autorização
separada:

- **ActivityWatch:** sinais de janela e inatividade do próprio computador;
  dados de uma janela não comprovam a duração do trabalho.
- **Nextcloud:** utilize autorização no navegador (Login Flow v2) ou uma
  senha de aplicativo individual. Selecione Agenda, Talk, Activity e Mail
  separadamente.
- **GitHub:** autentique sua conta individual. Eventos de código são marcadores
  de contexto, não medidores contínuos de trabalho.
- **Telegram:** faça login por QR e 2FA quando necessário. Escolha
  explicitamente os grupos autorizados para consulta; habilitar um grupo para
  coleta não o classifica automaticamente como contexto profissional.

Ao desativar uma fonte, novas consultas deixam de ocorrer. Revogue
credenciais diretamente no serviço de origem se não forem mais necessárias.

## Acompanhar suas horas

Na **Visão geral**, execute **Atualizar análise**. Na tela **Calendário semanal** (prova de conceito somente leitura), navegue entre semanas para visualizar os horários confirmados no Kimai ao lado das observações locais; blocos de agenda e atividade observada não são somados às horas registradas. Utilize **Atualizar do Kimai** para consultar novamente os lançamentos da semana e selecione blocos, inclusive os curtos, para visualizar seus horários e detalhes. Abra **Conciliação de horas**
para ver três situações distintas:

- **Já registrado:** o Kimai possui um lançamento correspondente; a
  ferramenta evita criá-lo novamente.
- **Atividade não confirmada:** existem sinais de atividade sem duração humana
  comprovada. Essas observações permanecem no histórico para reavaliação,
  sem publicação de horas fictícias.
- **Pendência que exige atenção:** uma situação efetivamente bloqueada ou
  uma aprovação que tenha perdido validade pode exigir tratamento específico.

Uma fila de revisão vazia não garante que toda a jornada foi registrada.
Para trabalho comprovado fora do computador, utilize **Informar horas**, com data, horários reais e descrição. Se houver pausa, abra **Informar pausa (opcional)** para descontá-la. Após validar a conexão com o Kimai, o lançamento manual confirmado pode ser publicado sem habilitar a publicação automática. Uma migração de um publicador legado ainda precisa ser reconciliada antes de publicar.

## Problemas comuns

| Sintoma | Verificação |
| --- | --- |
| Kimai não conecta | URL, token, fuso horário e permissões da API |
| Nenhum dado do computador | Serviço ActivityWatch e consentimento da fonte |
| Telegram não coleta | Conta conectada, grupos selecionados e ativação explícita |
| Período grande ou incerto | AFK, pausas, lacunas e fontes de contexto incompletas |
| Horas automáticas ainda não publicadas | A publicação automática exige autorização explícita |
| Resultado remoto incerto | Consulte o Kimai; não tente repetir POST/PATCH manualmente |

Veja [Homologação](HOMOLOGATION.md) e [Checklist de release](RELEASE_CHECKLIST.md)
para requisitos de instalação e distribuição. A versão de avaliação local não
deve substituir outro publicador sem um corte operacional verificado.


### Atualização de instalações legadas

Instalações novas não precisam de nenhuma autorização de migração. Ao
configurar explicitamente a conta pela primeira vez, o aplicativo registra
a origem local da instalação automaticamente, vinculada à conta verificada.
Trocar o endereço do servidor ou o token invalida essa autorização local,
inclusive se depois retornar à conexão anterior. Uma URL equivalente
(com ou sem a barra final) não é uma troca de conexão. A renovação de token
exige nova verificação, pois a configuração portátil não comprova que ele
pertence ao mesmo usuário. Restaurar configurações
em outro dispositivo não comprova a origem da instalação nem a exclusividade
do publicador da conta: a coleta e a análise continuam disponíveis, mas
a publicação requer a verificação única descrita abaixo. Uma restauração
sobre uma instalação já verificada preserva sua origem se a conexão não
mudar, e sempre preserva os bloqueios locais.

Após atualizar uma instalação antiga, restaurar em um dispositivo sem
origem conhecida ou trocar a conexão Kimai, a tela
**Informar horas** informa se é necessária uma verificação pelo responsável
pela implantação. Não é possível comprovar a exclusividade de um
publicador legado em outro computador pela interface local. O responsável
deve identificar e desativar os processos e agendamentos Python em todos
os dispositivos da conta, impedir sua reinicialização e, quando possível,
revogar a credencial específica do publicador antigo. Verifique também
que não restaram publicações de resultado incerto.

Somente para uma instalação verificada como nativa (inclusive após
restauração), sem histórico legado, execute uma vez no runtime e no diretório de dados da instalação:

```sh
php artisan automatic-kimai:complete-cutover --native-upgrade --verified-exclusive-writer
```

O parâmetro é uma declaração do operador após essa verificação externa,
não uma prova automática nem uma nova configuração para instalações novas.
Se existia um publicador Python, não use o modo nativo. Após interromper o
publicador antigo, prepare uma cópia privada e consistente dos três bancos
SQLite do histórico final (sem WAL, journal ou SHM ativos). Inclua também
telegram_audio_metadata.sqlite3 na raiz da cópia se existir no cache legado,
preservando os mesmos caminhos relativos. Verifique que
a cópia e os registros remotos pertencem à conta e ao servidor configurados.
No mesmo runtime e perfil PHP, execute:

```sh
php artisan automatic-kimai:import-legacy --legacy-cache=/caminho/snapshot --apply-import
php artisan automatic-kimai:migration-audit --legacy-cache=/caminho/snapshot --strict
php artisan automatic-kimai:complete-cutover --legacy-cache=/caminho/snapshot --verified-exclusive-writer
```

A conclusão valida a identidade, o catálogo, a paridade do histórico, o
hash do snapshot final e os registros publicados no Kimai configurado,
sob o bloqueio de publicação. A paridade dos metadados de áudio é
verificada separadamente da saúde do sampler. A saúde é conferida de novo
imediatamente antes de registrar a migração, com a data dessa conferência.
Isso comprova a disponibilidade naquele momento, não uma garantia de
funcionamento contínuo. Se houver divergência ou
resultado remoto incerto, não prossiga até reconciliar os dados. Os
comandos não enviam lançamentos ao Kimai nem habilitam a publicação automática.

Uma reimportação sem alterações no histórico de publicação ou rejeitada
antes de gravar mantém a autorização existente. A criação das tabelas de
importação é transacional: uma primeira tentativa rejeitada não deixa uma
migração fictícia bloqueando a publicação; uma alteração real exige
nova conclusão. As revisões do histórico são gravadas na mesma transação
SQLite dos dados; um marcador antigo restaurado após queda de energia
não autoriza uma revisão nova. Se houver falha entre commits, repita a importação a partir
do snapshot final antes de concluir a migração. Uma troca de endereço
bem-sucedida invalida a autorização anterior mesmo que se retorne ao
endereço original. Uma falha ao salvar a conexão não invalida a autorização
da conexão que permaneceu configurada.

A antiga flag de escrita não é mais uma configuração funcional. Uma
instalação nova não precisa dela. Se uma instalação já possuía migração
concluída com a escrita explicitamente desativada, o bloqueio é preservado
como estado privado de migração, inclusive ao salvar ou restaurar as
configurações. Não é copiado para outro computador. Para retomar essa
publicação, o responsável deve repetir a conclusão verificada do cutover
com a opção adicional `--resume-publication`. A retomada mantém um
bloqueio local pendente até a autorização e as credenciais serem gravadas
de forma durável. Se uma interrupção deixar esse bloqueio, corrija o
armazenamento e repita a conclusão verificada com a mesma opção. Se o
comando informar `CUTOVER_RESUME_INDETERMINATE`, não presuma que a
publicação está bloqueada: a autorização já foi gravada, mas a persistência
da remoção do bloqueio pendente não pôde ser confirmada. Repita a
verificação antes de continuar.

As credenciais obsoletas de escrita são retiradas ao salvar configurações,
antes de publicar e antes de gravar alterações no histórico importado.
O novo marcador de migração não é aceito pelo publicador antigo. Não há
rollback de código com autorização de escrita preservada: antes de
retornar a uma versão anterior, desative a publicação, verifique a
exclusividade do publicador e reconcilie os lançamentos feitos desde o
backup. Restaurar um backup anterior de credenciais e histórico também
restaura os controles daquela versão e requer nova reconciliação.
Nunca reative um publicador antigo para contornar um bloqueio.

A ativação de publicadores automáticos, inclusive o agendamento de
aprovações, exige consentimento vigente. Salvar uma nova configuração da
conta desativa esse consentimento. Lançamentos manuais confirmados não
dependem dele.

Uma instalação nova não dispõe de uma trava compartilhada com publicadores
legados em outros computadores. Para migrar uma conta para o PHP,
verifique e encerre esses publicadores antes de configurar um novo
dispositivo. O controle de exclusividade entre dispositivos exigiria
coordenação no servidor Kimai.
