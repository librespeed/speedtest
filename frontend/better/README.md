# Better pages

`index-better.html` and `stability-better.html` are alternative versions of the classic speed test and of the stability
test, with the same features and a different look. The other pages are not changed. The assets are in this folder:

- `styling/`: the color tokens (`tokens.css`), the layout (`better.css`), high contrast and the icons
- `javascript/`: the page scripts (`index.js`, `stability.js`) and the modules they use
- `locales/`: the translations (en, pt, es, sv, de, zh, zh-hant)
- `icons/` (see its README) and `vendor/` (uPlot, MIT), served from here so nothing leaves the server

## Options

| Option                         | URL parameter               |
| ------------------------------ | --------------------------- |
| Mode: auto, light or dark      | `?theme=auto\|light\|dark`  |
| Brand color (12 colors)        | `?brand=blue` (see `theme.js`) |
| Icon set (see `icons/README.md`) | `?icons=lucide`           |
| Weight of the icons            | `?weight=bold`              |
| Language                       | `?lang=en\|pt\|es\|sv\|de\|zh\|zh-hant`  |

Without `?lang=`, the language is the first supported one of the browser. The history of the tests is kept in the
browser only.

## Site defaults

`better-defaults.js` (empty in the repository) sets what a visitor sees the first time. In Docker, mount a file over
`/speedtest/better-defaults.js`. The comments in the file list the values.

## Server names

An entry of `server-list.json` can carry `names`, the name of the server in each language of the pages, next to `name`:

```json
{ "name": "Local Server", "names": { "pt": "Servidor local", "sv": "Lokal server" }, "server": "/backend" }
```
