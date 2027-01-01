# Plugin WordPress "Controle Online Status"

1. Compacte a pasta `controleonline-status/` em zip e envie em Plugins > Adicionar novo > Enviar plugin.
2. Em Configurações > Geral, preencha **Origem da página de status** com o endereço público de status da
   **nossa API** (app-community#2056). O plugin nunca fala com o monitor direto nem conhece o endereço dele;
   sem origem configurada, a página mostra a última leitura guardada ou o aviso de indisponível.
3. Ao ativar, a página `/status` é criada (se não existir) com o template do plugin. Também dá para usar o
   shortcode `[controleonline_status]` em qualquer página.
4. Só aparecem os serviços marcados como públicos no monitor (padrão: interno).

## Cores e textos

- Layout segue o protótipo do Design/UX (api-monitor#75): cartão da situação geral, aviso de leitura
  desatualizada no topo, erro com "Tentar novamente", lista vazia e marcador de forma além da cor.
- Cores em `assets/controleonline-status.css`, como variáveis `--co-status-*` (claro e escuro por
  `prefers-color-scheme`), que seguem `--co-theme-*` do tema quando existem. O tema pode sobrescrever.
- Textos em inglês com text domain `controleonline-status`; tradução pt_BR em `languages/`.
  Ao mudar textos, regenere o `.pot` (`wp i18n make-pot . languages/controleonline-status.pot`),
  atualize o `.po` e compile o `.mo`.
