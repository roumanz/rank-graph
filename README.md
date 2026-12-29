# ORIS Ranking Tracker (`rank-graph`)

Webová aplikace pro vizualizaci historického vývoje pořadí závodníků v orientačním běhu v rankingu ČSOS (ORIS) s lokálním kešováním do databáze.

Živá instance běží na: `https://rankst.rouman.eu/`

## Hlavní funkce

* **Výběr rankingu:** lesní (`ranktype=2`) a sprintový (`ranktype=8`) od března 2025, standardní (`ranktype=1`) od března 2013 do konce roku 2025. V roce 2025 vycházely souběžně a počítají se jinak, proto se do jedné čáry nespojují.
* **Volba období:** předvolby *Poslední rok*, *3 roky* a *Celá historie* nebo vlastní rozsah *Od – Do* po jednotlivých měsících.
* **Vyhledávání závodníků a oddílů:** našeptávač podle jména nebo registračního čísla (např. `TZL8808`) a rychlé načtení členů oddílu podle zkratky (např. `TZL`).
* **Interaktivní graf (Chart.js):** 1. místo nahoře, logaritmická osa (čelo i stovky míst v jednom grafu), jména přímo u čar, zvýraznění závodníka najetím nebo klepnutím, u smíšeného výběru filtr muži / ženy.
* **Tabulka:** aktuální pořadí, změna za zvolené období a pořadí po měsících, s řazením. U období nad dva roky ukazuje konec každé sezony.
* **Sdílení situace přes URL:** stav zvoleného rankingu, období i vybraných závodníků se ukládá do parametrů URL pro snadné sdílení odkazu.

## Jak fungují data z ORISu

* Rankingy a období, ze kterých mají data, jsou v konstantě `RANKING_TYPES` v `api.php`.
* Měsíční žebříčky se stahují jako CSV export ze středníkem (`;`):
  `https://oris.ceskyorientak.cz/ranking_export?date=YYYY-MM-DD&sport=1&gender=M|F&ranktype=1|2|8&csv=1`
* Stažené měsíční snímky se ukládají do tabulek `ranking_snapshots` a `rankings`, takže se každý měsíc stáhne jen jednou. Chybějící měsíce se stahují po čtyřech od nejnovějších, stránka si o další řekne sama.
* Registračka se změnou oddílu mění. Tabulka `registrations` proto drží pro každý rok od 2013 registračku, oddíl a ORIS ID závodníka (z `getRegistration&sport=1&year=RRRR`) a čára se skládá podle ORIS ID. Nic dalšího se z registrací neukládá. Letošek se obnovuje jednou za týden, chybějící roky doplní akce `registrations`, kterou si stránka zavolá sama.

## Struktura repozitáře

* `.github/workflows/deploy.yml` – automatické nasazení na hosting přes FTP po pushnutí do `main` (s vyloučením `config.php` na serveru).
* `index.html`, `style.css`, `app.js` – frontend a vykreslování grafu.
* `vendor/chart.js-4.4.3/` – knihovna Chart.js (MIT), uložená přímo v projektu, aby graf nezávisel na cizím serveru.
* `api.php` – backend v PHP (akce `types`, `search`, `series`, stahování a parsování CSV, práce s MySQL přes PDO).
* `database.sql` – SQL schéma databázových tabulek.
* `config.example.php` – vzor konfigurace připojení k databázi (`config.php` není verzován a udržuje se přímo na serveru).

## Nasazení a provoz

1. Vytvořit tabulky v MySQL podle `database.sql`.
2. Na hostingu (Wedos, PHP 8.3) připravit soubor `config.php` podle `config.example.php` s přihlašovacími údaji k databázi.
3. Nastavit FTP secrets v GitHub Actions a pushnout změny do větve `main`.

## Změny

Co kdy přibylo, je v [CHANGELOG.md](CHANGELOG.md).

## Licence

[MIT](LICENSE). Přiložená knihovna Chart.js má vlastní licenci MIT, data o rankingu a registracích patří ORISu.
