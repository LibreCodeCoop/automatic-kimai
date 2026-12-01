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
Para trabalho comprovado fora do computador, utilize **Informar horas**, com data, horários reais e descrição. Se houver pausa, abra **Informar pausa (opcional)** para descontá-la. A publicação em servidor
depende da política autorizada para a instalação.

## Problemas comuns

| Sintoma | Verificação |
| --- | --- |
| Kimai não conecta | URL, token, fuso horário e permissões da API |
| Nenhum dado do computador | Serviço ActivityWatch e consentimento da fonte |
| Telegram não coleta | Conta conectada, grupos selecionados e ativação explícita |
| Período grande ou incerto | AFK, pausas, lacunas e fontes de contexto incompletas |
| Horas ainda não publicadas | O publicador pode estar em modo somente leitura |
| Resultado remoto incerto | Consulte o Kimai; não tente repetir POST/PATCH manualmente |

Veja [Homologação](HOMOLOGATION.md) e [Checklist de release](RELEASE_CHECKLIST.md)
para requisitos de instalação e distribuição. A versão de avaliação local não
deve substituir outro publicador sem um corte operacional verificado.
