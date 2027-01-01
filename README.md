[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/controleonline/api-monitor/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/controleonline/api-monitor/?branch=master)

# api-monitor

API do C3PO, o monitor da Controle Online: fork do [api-community](https://github.com/ControleOnline/api-community) (PHP/Symfony + API Platform) com o checador, os alertas e a gestão de empresas, usuários e serviços. Responde em `/`; o painel [app-monitor](https://github.com/ControleOnline/app-monitor) fica em `/admin`.

## Escopo

- Checador (`GET /monitor/run`, cron de minuto em minuto), alertas por e-mail, Telegram e WhatsApp, e IA.
- Serviços lidos do banco de cada cliente (modelo multi-tenancy), do SDK de healthcheck e de monitores cadastrados.
- `/mcp` próprio com as ferramentas `monitor_*`.
- `GET /monitor/status/page` (publico, cache de 60 s): só os serviços marcados como públicos; usado pelo plugin em `wordpress-plugin/`.
- Código do api-community acompanhado pelo remote `upstream`.

## Instalacao

[Instalacao na wiki](https://github.com/ControleOnline/api-monitor/wiki/Instalacao)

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
