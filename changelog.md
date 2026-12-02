# Changelog

## 1.0.9

- Uzel menu může mít víc tlačítek CTA. Počet určuje `node_cta_max` (výchozí 3, rozsah 1–3). Když v publikované konfiguraci klíč chybí, použije se 3.
- Stávající jedno CTA se migrací přesune do sloupce `ctas` a původní sloupce `cta_type`, `cta_link`, `cta_label` a `cta_target` se smažou.
- GraphQL má nové pole `ctas`. Pole `cta` vrací první platné tlačítko.
