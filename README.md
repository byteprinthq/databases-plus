# Databases

Work with the databases of a server right in the panel: look into tables, change rows, run SQL, import, export and copy.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The rows of a table, with the list of tables beside them](art/page.webp)

## What you get

- **Tables** with their size and number of rows, their columns, indexes and foreign keys, and the statement that creates them.
- **Rows** page by page, sorted by any column, searched in one column or in all. One press opens a row: change it, delete it or add a new one, with NULL,
  long texts, JSON, dates, choices and binary values shown for what they are. Before saving you see old and new side by side, and for 15 seconds after it
  there is "Undo". The key of a row is only changed on purpose. Tables without a primary key can be read, but not changed row by row.
- **Your own SQL** with the results as tables. Statements that change or delete something say what they will hit and wait for your yes.
  Your last statements are remembered for you alone.
- **Import** of `.sql` and `.sql.gz` with progress. Large files arrive in parts and are worked off in the background. Before it begins, the page says
  which tables the file replaces, deletes or adds to. At the first mistake it stops and says the line and the reason in plain words.
- **Export** of the whole database or of chosen tables, as `.sql` or `.csv`, packed if you like. Views, triggers, procedures and functions come along.
  A `.csv` is either safe to open in Excel or exact for importing it again.
- **Copy** one database of a server into another one of the same server, and **empty** a database after typing its name.
- **Into phpMyAdmin with one press**, if you run one. No password passes through the browser.

## Every feature in pictures

### Open the tools

The page Databases of a server gets a button that leads here.

![The list of databases with "Open database tools"](art/entry.webp)

### Find and change rows

Search in one column or in all.

![A search in the table of players](art/search.webp)

One press opens a row to change or delete it.

![A row open for editing](art/row.webp)

### See how a table is built

![Columns, indexes and foreign keys of a table](art/structure.webp)

### Run your own SQL

![A query and its result](art/sql.webp)

A statement that deletes something says what it hits and waits for your yes.

![The question before a statement without WHERE runs](art/sure.webp)

### Export and import

An export is ready to download when it is done.

![Import and export with one finished file](art/files.webp)

Before an import begins, the page says which tables the file replaces.

![A chosen file and the tables it replaces](art/import.webp)

### Copy or empty a database

![Copy into another database, or empty this one](art/more.webp)

Emptying asks for the name of the database.

![The question before a database is emptied](art/empty.webp)

### Switch parts off for the panel

![The Databases settings in the admin area](art/admin.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The Databases page in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The Databases page on a phone">

It works with MariaDB and MySQL. Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese.

## Install

    byp install https://github.com/byteprinthq/databases-plus

You need Pterodactyl v2 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The panel's queue worker and scheduler (cron) have to run, as Pterodactyl asks for anyway.

The panel itself connects to the databases. Two things have to be true for that:

- The address of the database host under Admin, Databases is one the panel can reach.
- The database takes connections from the panel's address. "Connections from" set to `%` always works.

## Settings

Admin, Extensions, Databases. Each part can be switched off.

| Setting | At first | What it does |
|---|---|---|
| Seconds for one statement | 15 | Then it is stopped, on the database, too. It keeps one PHP process of the panel busy for that time |
| Rows of a result | 500 | Own SQL shows at most this many |
| Statements to remember | 50 | For each person and database, encrypted. 0: none |
| Largest file to import | 512 MiB | Unpacked, a file may be eight times as large |
| Largest exported file | 2048 MiB | The three newest files of each database are kept |
| All files together | 20480 MiB | Of all servers. 1 GiB of the panel's disk always stays free, whatever stands here |
| Hours to keep files | 24 | Then exported files are deleted from the panel |
| Not for these hosts | none | Names of database hosts where all of this is off |
| Address and key of the sign-in script | none | See below. Without them there is no button for phpMyAdmin |

## phpMyAdmin

You need a phpMyAdmin of your own that reaches the same database hosts. Setting it up takes five minutes:

1. Copy `phpmyadmin/byteprint-signon.php` from this package into the folder of phpMyAdmin, next to its `index.php`.
2. Make a long random text, for example with `openssl rand -hex 32`.
3. Open the copied file. Set `PANEL` to the address of your panel and `KEY` to the random text.
4. Add this to phpMyAdmin's `config.inc.php`, after the servers that are there already:

   ```php
   $i++;
   $cfg['Servers'][$i]['auth_type'] = 'signon';
   $cfg['Servers'][$i]['SignonSession'] = 'ByteprintSignon';
   $cfg['Servers'][$i]['SignonURL'] = 'byteprint-signon.php';
   $cfg['Servers'][$i]['LogoutURL'] = 'byteprint-signon.php';
   ```

   If it is not the first server there, set `SERVER` in the script to its number.
5. In the settings of this extension, enter the address of the script, such as `https://db.example.com/byteprint-signon.php`, and the same random text as the key.

`PANEL_INSIDE` and `HOSTS` in the script are for setups where phpMyAdmin reaches the panel or a database host under another address than people do.

How it works: the panel gives the browser a ticket that works once and for 45 seconds, and the browser sends it to the script in the body of a form. The script swaps it for
the sign-in, straight from server to server, and keeps that in phpMyAdmin's session. Neither the ticket nor a password stands in an address, in the browser's history or in
a log of the web server. The key can fetch the sign-in of a database only together with a fresh ticket. Use https for both.

## With Plans

Plans can set, for each egg: whether data may be changed (rows, statements that write, import, copy, empty, phpMyAdmin), whether there is an SQL console (phpMyAdmin needs both), and the largest file to import. Export stays. The databases themselves are never touched, and an export or import that runs finishes.

The page is not shown for a server that may make no database (limit 0) and has none, with or without Plans.

## Through Zrzur

With Zrzur Bot, whoever started an import, export or copy that took a minute or longer hears through Zrzur that it is finished or failed. Without Zrzur Bot nothing is sent, as before.

## Rights

The owner of a server and administrators may do everything. For subusers there are six rights. Each also needs the panel's own right to list databases:

| Right | Allows | Needs as well |
|---|---|---|
| `ext.databases-plus.see` | see tables, structure and rows | |
| `ext.databases-plus.change` | add, change and delete rows | see. To empty a database: the panel's right to delete databases |
| `ext.databases-plus.sql` | run own SQL | see. For statements that change something: change |
| `ext.databases-plus.import` | import files | change |
| `ext.databases-plus.export` | export and download | see |
| `ext.databases-plus.open` | open phpMyAdmin | the panel's right to see database passwords |

Copying needs see, change, import and export. The server's activity log says who did what in which database and table, but never a value, a statement or a password.

## Safety

- Every connection uses the database's **own** user and password, never the administrator of the host. What that user may not reach, nobody reaches here.
- One statement at a time goes to the database, and `LOAD DATA`, `INTO OUTFILE`, changes to users and passwords and prepared statements are refused.
- Everything that only looks runs in a transaction that cannot write: browsing, counting, exports, and every statement of people who may not change
  anything. A view or function that would write fails there. `SET` counts as reading only with finished values such as `SET @a = 1`.
- The password of the database user cannot be changed from here, also not from inside a procedure, trigger or event, as far as the text shows. If it was
  changed somewhere all the same, the page says that the panel can no longer sign in and offers those with the panel's right to it a new one. It asks first, then shows
  where the new one has to go.
- Imports, exports, copying and emptying run in the background. Before every part they look again: is the person still there, with the same rights, and is
  the server neither suspended nor being moved? If not, they stop and say so.
- When a statement takes too long or the connection breaks, it is ended on the database, too. If we cannot know whether it was still carried out, the page
  says exactly that.
- A row is changed only if it still looks as it did when you opened it, and only if exactly that one row is hit.
- "Undo" puts the old values back only if nobody changed the row since, and only if the row is then what it was, to the last digit. It is not offered where
  that cannot be promised: when other rows or a trigger went along, for geometry, and for values over 1 MiB.
- Texts that Excel would run as formulas get an apostrophe in front, because players choose their own names. Choose "To import again" for exact values.

## Limits

- Statements that create or change tables are saved by MySQL and MariaDB at once. An import that stops half way leaves behind what came before the line it names.
- The panel's own activity page shows its sentences only in English. With any other language it needs the extension Languages; the pages of this extension do not.
- Uploads go through the panel, so a proxy in front of it has to let through requests of 4 MiB.
- Imported files have to be UTF-8, or name another character set that is supported with `SET NAMES`. Files of PostgreSQL and SQLite are not read.
- Statements in a file that have no place here, such as `CREATE DATABASE`, `USE` or `GRANT`, are left out, and the page says how many.
- What you import belongs to the user of the database: views, triggers and procedures lose the `DEFINER` of the old place.
- A table without a primary key has to be exported in one go. If that takes too long, the page says so.
- While an export runs, the game may go on writing. Tables are read one after the other, so they can differ by those moments.
- Values longer than 1 MiB can be exported, but not edited in the page.
- What the page says about a file before its import comes from its first 16 MiB.
- The number of rows in the list of tables is the estimate of the database, so it says "about". Below the open table it is counted, up to a limit.

## What leaves your panel

Connections to your own database hosts, and what your own phpMyAdmin fetches. Nothing else, and nothing goes to us.

## Remove it

    byp remove databases-plus

This also deletes the exported files, the list of imports and exports, and the statements people ran. Nothing of it stays on the panel.

If you **switched it off** under Admin, Extensions before removing it, the panel no longer calls it, and these stay: the folder
`storage/app/databases-plus`, the tables `dbplus_tasks` and `dbplus_history`, and the line `2026_12_23_030000_create_dbplus_tables` in the table
`migrations`. Switch it on again before you remove it, or delete them yourself.

The databases of the servers are not touched either way. If you set up phpMyAdmin, delete `byteprint-signon.php` there and its lines in `config.inc.php`.

## Build it yourself

    byp dev

Tests: `tests/units.php` needs only PHP and `tests/scan.test.mjs` only Node. The others run inside a test panel with a database host and make servers, databases and
people of their own: `php tests/bench.php panel "<name of the host>"`, and the same with `walls` (attacks) and `undo`. Not on a panel people use.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
