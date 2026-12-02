# Changelog

## 1.0.9.1

- Editace položky menu po uložení neselhává na chybějícím sloupci `ctas`. Nová migrace `move_menu_item_cta_to_ctas` se načítá z balíčku a staré migrace se nemění.
- Přepnutí typu odkazu, datového typu nebo nadřazené položky znovu vykreslí formulář, takže se ukážou pole, která k danému typu patří.

## 1.0.9

- Uzel menu může mít víc tlačítek CTA. Počet určuje `node_cta_max` (výchozí 3, rozsah 1–3). Když v publikované konfiguraci klíč chybí, použije se 3.
- Stávající jedno CTA se migrací přesune do sloupce `ctas` a původní sloupce `cta_type`, `cta_link`, `cta_label` a `cta_target` se smažou.
- GraphQL má nové pole `ctas`. Pole `cta` vrací první platné tlačítko.
