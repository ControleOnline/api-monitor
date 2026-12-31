[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/controleonline/api-monitor/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/controleonline/api-monitor/?branch=master)

# api-monitor

API do C3PO, o monitor da Controle Online: fork do [api-community](https://github.com/ControleOnline/api-community) (PHP/Symfony + API Platform) com o checador, os alertas e a gestão de empresas, usuários e serviços. Responde em `/`; o painel [app-monitor](https://github.com/ControleOnline/app-monitor) fica em `/admin`.

## Escopo (v0.2.10)

- Checagens HTTP/WebSocket dos servicos (`/monitor/run`, cron de minuto em minuto), com servicos do banco do cliente, do `healthcheck-sdk` e de monitores autorregistrados.
- Incidentes abertos como issue no Paperclip e no GitHub; alertas por e-mail, Telegram e WhatsApp.
- `GET /monitor/status` (publico), `POST /monitor/heartbeat` (dead-man switch) e `/mcp` com ferramentas `monitor_*`.
- `GET /monitor/status/page` (publico, cache de 60 s): só os serviços marcados como públicos; usado pelo plugin em `wordpress-plugin/`.
- Somente 19 recursos do API Platform expostos (allowlist): [Recursos da API](https://github.com/ControleOnline/api-monitor/wiki/Recursos-da-API).
- Codigo do api-community acompanhado pelo remote `upstream`.

## Documentacao

[Wiki do api-monitor](https://github.com/ControleOnline/api-monitor/wiki): API, MCP, autorregistro, variaveis de ambiente, deploy.

### Contact for Developers

<a href="https://chat.whatsapp.com/EjMN2VQ8jnf2J02FYtzitq" target="_blank">
  <img src="https://static.whatsapp.net/rsrc.php/yZ/r/JvsnINJ2CZv.svg" />
</a>

### Top contributors

<a href="https://github.com/ControleOnline/api-monitor/graphs/contributors" target="_blank">
  <img src="https://contrib.rocks/image?repo=ControleOnline/api-monitor" />
</a>

## Links obrigatorios

- [Documentacao para clientes](http://ajuda.controleonline.com/)
- [Site institucional](http://controleonline.com/)
- [Wiki tecnica](https://github.com/ControleOnline/api-monitor/wiki)
