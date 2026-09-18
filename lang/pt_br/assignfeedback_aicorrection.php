<?php
// This file is part of Moodle - http://moodle.org/.

/**
 * Brazilian Portuguese strings for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Correção por IA';
$string['enabled'] = 'Correção por IA';
$string['enabled_help'] = 'Envia as submissões em PDF desta atividade ao serviço de correção por IA.';
$string['default'] = 'Ativada por padrão';
$string['default_help'] = 'Ativa este método de feedback inicialmente em novas tarefas.';
$string['submissionrequirements'] = 'Requisitos da submissão';
$string['submissionrequirements_desc'] = 'A correção por IA processa um arquivo PDF de até 10 MB. Os limites de upload do site, curso e tarefa também precisam permitir 10 MB.';
$string['mode'] = 'Publicação do resultado';
$string['mode_help'] = 'No modo supervisionado, o professor revisa antes da publicação. No automático, nota e feedback são publicados assim que retornam do serviço.';
$string['mode_autocorrected'] = 'Automática — publicar imediatamente';
$string['mode_supervised'] = 'Supervisionada — aguardar revisão do professor';
$string['promptmode'] = 'Prompt de correção';
$string['promptmode_help'] = 'A correção padrão usa a estrutura institucional de trabalhos. A personalizada substitui essa camada pedagógica pelo objetivo, instruções e rubrica ponderada definidos aqui. Segurança, idioma e formato de saída continuam controlados pelo serviço.';
$string['promptmode_standard'] = 'Correção padrão';
$string['promptmode_custom'] = 'Correção personalizada';
$string['defaultpublicationmode'] = 'Publicação padrão';
$string['defaultpublicationmode_desc'] = 'Modo inicial de publicação para novas tarefas. O supervisionado é recomendado.';
$string['defaultpromptmode'] = 'Prompt padrão';
$string['defaultpromptmode_desc'] = 'Modo de prompt inicial para novas tarefas.';
$string['defaultinstitution'] = 'Nome padrão da instituição';
$string['defaultinstitution_desc'] = 'Instituição citada no feedback do modo padrão. Pode ser alterada em cada tarefa.';
$string['institution'] = 'Nome da instituição';
$string['additionalinstructions'] = 'Instruções adicionais';
$string['additionalinstructions_help'] = 'Complementa as regras institucionais padrão. Não substitui regras de segurança, escala, formato de saída ou idioma.';
$string['standardpoints'] = 'Pontos das seções padrão';
$string['standardpoints_help'] = 'Pontos de cada seção canônica do trabalho. Seções com zero são avaliadas qualitativamente. O total deve ser exatamente 100.';
$string['section_title'] = 'Título';
$string['section_abstract'] = 'Resumo';
$string['section_introduction'] = 'Introdução';
$string['section_development'] = 'Desenvolvimento e análise';
$string['section_conclusion'] = 'Conclusão';
$string['section_references'] = 'Referências';
$string['projecttype'] = 'Tipo de trabalho';
$string['evaluationobjective'] = 'Objetivo da avaliação';
$string['correctioninstructions'] = 'Instruções de correção';
$string['rubric'] = 'Rubrica ponderada';
$string['rubric_help'] = 'Adicione de 1 a {$a} critérios. Os pesos devem totalizar exatamente 100%. A ordem exibida também é enviada ao corretor.';
$string['rubric_jsrequired'] = 'O JavaScript é necessário para editar a rubrica estruturada.';
$string['loadstandardbaseline'] = 'Importar base padrão';
$string['addcriterion'] = 'Adicionar critério';
$string['criterion'] = 'Critério';
$string['criterionid'] = 'Identificador';
$string['criterionname'] = 'Nome';
$string['criteriondescription'] = 'Descrição';
$string['criterionweight'] = 'Peso (%)';
$string['removecriterion'] = 'Remover critério';
$string['moveup'] = 'Mover critério para cima';
$string['movedown'] = 'Mover critério para baixo';
$string['weighttotal'] = 'Total: {$a}%';
$string['confirmbaseline'] = 'A importação substituirá os campos personalizados e a rubrica atuais. Continuar?';
$string['configsnapshot'] = 'Configuração usada';
$string['lastupdated'] = 'Última atualização';
$string['publishreviewed'] = 'Publicar esta correção revisada';
$string['publishreviewed_desc'] = 'Salva a nota, torna o feedback da IA visível ao aluno e registra quem realizou a revisão. Para usar outra nota, desmarque a opção acima e informe manualmente a nota final.';
$string['publishreviewedbutton'] = 'Publicar nota e encerrar avaliação';
$string['publishretrybutton'] = 'Salvar feedback e liberar nova tentativa';
$string['retryworkflow'] = 'Habilitar fluxo de novas tentativas';
$string['retryworkflow_desc'] = 'Configura esta tarefa para tentativas ilimitadas, liberadas manualmente. Isso permite ao professor salvar o feedback e abrir uma nova tentativa sem encerrar a atividade para o aluno.';
$string['useaiscore'] = 'Copiar a pontuação da IA para o campo de nota do Moodle';
$string['requestrecorrection'] = 'Solicitar nova correção por IA';
$string['requestrecorrection_desc'] = 'Enfileira novamente esta tentativa com a configuração atual da tarefa. Use após alterar a rubrica ou as instruções.';
$string['status'] = 'Status';
$string['status_pending'] = 'Aguardando submissão';
$string['status_queued'] = 'Na fila de correção';
$string['status_awaitingcorrection'] = 'Aguardando correção';
$string['status_completed'] = 'Corrigida';
$string['status_published'] = 'Nota publicada';
$string['status_failed'] = 'Falha na correção';
$string['status_awaitingreview'] = 'Aguardando revisão do professor';
$string['status_invalidated'] = 'Correção anterior invalidada após a exclusão da submissão';
$string['score'] = 'Pontuação da IA';
$string['scoreof'] = '{$a->score} / 100';
$string['countingscore'] = 'Pontuação considerada na nota: {$a->score} / 100 — a melhor entre as tentativas deste aluno, não necessariamente esta tentativa.';
$string['feedback'] = 'Feedback da IA';
$string['itembreakdown'] = 'Detalhamento por critério';
$string['itemscore'] = 'Pontuação';
$string['itemmaximum'] = 'Máximo';
$string['itemfeedback'] = 'Feedback';
$string['aidisclosure'] = 'Esta avaliação foi produzida automaticamente por inteligência artificial.';
$string['aidisclosuresupervised'] = 'Esta avaliação foi produzida por inteligência artificial e revisada por um professor.';
$string['nofeedbackyet'] = 'Ainda não há correção por IA disponível.';
$string['awaitingreviewstudent'] = 'A correção por IA está pronta e aguarda a revisão do professor. A pontuação e o feedback detalhado aparecerão aqui após a publicação.';
$string['pendingmessage'] = 'A submissão foi salva e está aguardando a correção por IA. Aguarde e mantenha esta tela aberta para acompanhar; o processamento continua mesmo se você sair.';
$string['reviewreadymessage'] = 'Correção concluída. Revise o resultado e escolha entre encerrar a avaliação ou publicar o feedback e liberar uma nova tentativa.';
$string['transientretryqueued'] = 'O serviço de IA ficou temporariamente indisponível. Nova tentativa automática {$a->attempt} de {$a->max} agendada.';
$string['error_additionalinstructionslong'] = 'As instruções adicionais devem ter no máximo 20.000 caracteres.';
$string['error_institutionrequired'] = 'O nome da instituição é obrigatório no modo padrão.';
$string['error_standardpointstotal'] = 'Os pontos das seções padrão devem totalizar exatamente 100; o total atual é {$a}.';
$string['error_projecttyperequired'] = 'O tipo de trabalho é obrigatório no modo personalizado.';
$string['error_projecttypelong'] = 'O tipo de trabalho deve ter no máximo 100 caracteres.';
$string['error_objectiverequired'] = 'O objetivo da avaliação é obrigatório no modo personalizado.';
$string['error_objectivelong'] = 'O objetivo deve ter no máximo 5.000 caracteres.';
$string['error_correctioninstructionslong'] = 'As instruções de correção devem ter no máximo 20.000 caracteres.';
$string['error_rubricrequired'] = 'O modo personalizado exige ao menos um critério na rubrica.';
$string['error_rubrictoomany'] = 'A rubrica pode conter no máximo {$a} critérios.';
$string['error_criterionid'] = 'O critério {$a} precisa de um identificador único em minúsculas, usando apenas letras, números, hífen e sublinhado.';
$string['error_criterionduplicate'] = 'O identificador “{$a}” está repetido na rubrica.';
$string['error_criterionname'] = 'O critério {$a} precisa de um nome com até 150 caracteres.';
$string['error_criteriondescription'] = 'O critério {$a} precisa de uma descrição com até 2.000 caracteres.';
$string['error_criterionweight'] = 'O critério {$a} precisa de peso maior que zero e de no máximo 100%.';
$string['error_rubricweighttotal'] = 'Os pesos da rubrica devem totalizar exatamente 100%; o total atual é {$a}%.';
$string['error_rubrictoolarge'] = 'A rubrica é muito grande. Reduza as descrições dos critérios.';
$string['error_filetoolarge'] = 'O PDF enviado ultrapassa o limite de {$a} da correção por IA.';
