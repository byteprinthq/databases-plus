# Databases

PostgreSQL, MongoDB and Redis for the servers of your panel, beside the MySQL and MariaDB it knows already, and a desk for all of them: look into tables,
documents and keys, change them, run SQL, import, export, and keep copies by plan.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The rows of a table, with the list of tables beside them](art/page.webp)

## What you get

- **Four kinds of databases.** You add hosts for PostgreSQL, MongoDB and Redis or Valkey, and people make databases on them in the panel's own page Databases,
  within the limit the server has there anyway, with one button for every kind. Each gets a user of its own that reaches nothing else.
- **A check that says what is wrong.** Every host is tried for real when you save it: reached, version, rights, a trial database made, used and removed.
- **The desk for each kind**: tables, rows and SQL for MySQL, MariaDB and PostgreSQL; collections and documents as a form or as JSON for MongoDB, with filters and
  pipelines that only read; keys by name and type with their time to live for Redis, and a command line.
- **Access ready to copy**: command line, address, JDBC and `.env`, with the password hidden until you ask for it.
- **Size, rows and open connections**, now and over 30 days, and a button that closes a connection.
- **Copies** of every kind, MySQL and MariaDB too, by hand or by plan, with locks, brought back with one press after the present state was copied too.
- **Users who only read**, for a website or a map. The database itself holds them to it.
- **Saved queries**, for yourself or for everybody who may use the databases of the server.
- **One database for several servers** of the same owner.
- **Moving in**: take a MySQL, MariaDB or PostgreSQL database over from another host, after a check. Off until you allow it.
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

MySQL and MariaDB have every tab the other kinds have: tables, SQL, import and export, copies, state and users, copy and empty.

## Every feature in pictures

### Add a host for another kind

![Hosts for PostgreSQL, MongoDB and Redis with what their check said](art/hosts.webp)

![Adding a host](art/host.webp)

### Make a database of the kind you need

On the panel's page Databases. As soon as there is a host of another kind, one button makes a database of any kind, MySQL too. Without such a host the page stays as it was.

![The databases of a server, of every kind](art/kinds.webp)

![Making a new database](art/make.webp)

![How a program gets in, with the password hidden](art/access.webp)

### Work with documents of MongoDB

![A collection with a filter](art/documents.webp)

![A document as a form](art/document.webp)

### Work with keys of Redis

![Keys with their type and time to live](art/keys.webp)

![One key and its fields](art/key.webp)

### See how a database is doing

![Size, rows and connections over thirty days, and who is connected](art/state.webp)

### Keep copies

![Copies by hand and by plan](art/copies.webp)

### Save a query

![Saved queries below the editor](art/kept.webp)

### Take a database over from another host

![Where the database comes from, checked first](art/fetch.webp)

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

It works with MariaDB 10.3 and newer, MySQL 8, PostgreSQL 12 and newer, MongoDB 5 and newer, Redis 6.2 and newer, and Valkey. MongoDB and Redis are not part of this package: you run them, the panel only talks to them. Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese.

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/databases-plus/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/databases-plus

The panel's queue worker and scheduler (cron) have to run, as Pterodactyl asks for anyway.

The panel itself connects to the databases. Two things have to be true for that:

- The address of the database host under Admin, Databases is one the panel can reach.
- The database takes connections from the panel's address. "Connections from" set to `%` always works.

## The hosts

Admin, Database kinds. The panel itself connects to them, and so do the game servers. Nothing has to be installed in the panel: it speaks to PostgreSQL, MongoDB and Redis
with small clients of its own, without the PHP extensions of that name.

| Kind | What its user needs | What to know |
|---|---|---|
| PostgreSQL 12 or newer | `CREATEDB` and `CREATEROLE`, no superuser needed | Passwords are only sent as SCRAM-SHA-256. Versions 12 and 13 do not use it by themselves: set `password_encryption = scram-sha-256`, give the administrator a new password and write `scram-sha-256` in `pg_hba.conf`. The check names databases every user of the host may enter, and how to close them |
| MongoDB 5 or newer | the role `root`, or `userAdminAnyDatabase`, `dbAdminAnyDatabase`, `readWriteAnyDatabase` and `clusterMonitor` | Access control has to be on |
| Redis 6.2 or newer, Valkey | a user who may manage access lists, usually `default` | Start it with an `aclfile`, or it forgets its users when it restarts. The panel then makes them again within the hour |

In Redis all servers share one keyspace, so each database is a prefix: `s12_shop:`. Its user reaches only keys that begin with it, and may not run `KEYS`, `SCAN`, `FLUSHDB` or
anything else that would show or touch the keys of others. Programs need a setting for the prefix. An older Redis is refused, because there all servers
would share one password or hear each other's messages. A Redis cluster cannot be used.

Encryption: without, with any certificate, or with a checked certificate, also of an authority of your own.

When a server is deleted while the host of a database does not answer, the database and its users wait to be removed. That holds for MySQL and MariaDB too. The page "Database kinds" shows what is still open, and the panel tries again every hour.

## Copies

They lie packed in `storage/app/databases-plus-copies` on the machine of the panel, not in the files of the server and not in its backups. Copy that folder with your own
backup of the panel, and download the ones that matter: who loses the panel's disk loses them too. Before a copy is brought back, the present state is copied. With
Planner installed, planned copies show in its calendar and wait while other work runs on the server.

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
| Copies of one database | 14 | By hand and by plan together |
| Copies of one server | 1024 MiB | All of its databases together |
| Bring over from other hosts | off | Lets people type the address of a host the panel connects to. See Safety |
| Ports for bringing over | 3306-3310, 5432-5440, 6432, 6543, 25060, 25061 | Others are refused |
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

Plans can set, for each egg: whether data may be changed (rows, statements that write, import, copy, empty, phpMyAdmin), whether there is an SQL console (phpMyAdmin needs both), the largest file to import, and whether PostgreSQL, MongoDB and Redis can be made. Export stays. The databases themselves are never touched, and an export or import that runs finishes.

The page is not shown for a server that may make no database (limit 0) and has none, with or without Plans.

## Through Zrzur

With Zrzur Bot, whoever started an import, export or copy that took a minute or longer hears through Zrzur that it is finished or failed. Without Zrzur Bot nothing is sent, as before.

## Rights

The owner of a server and administrators may do everything. For subusers there are seven rights. Each also needs the panel's own right to list databases:

| Right | Allows | Needs as well |
|---|---|---|
| `ext.databases-plus.see` | see tables, structure and rows | |
| `ext.databases-plus.change` | add, change and delete rows | see. To empty a database: the panel's right to delete databases |
| `ext.databases-plus.sql` | run own SQL | see. For statements that change something: change |
| `ext.databases-plus.import` | import files | change |
| `ext.databases-plus.export` | export and download | see |
| `ext.databases-plus.copies` | make, lock and delete copies, set the plan | see. To bring one back: change. To download: export |
| `ext.databases-plus.open` | open phpMyAdmin | the panel's right to see database passwords |

Making a database, a new password and removing one ask for the panel's own rights for exactly that. A user who only reads needs the panel's rights to change a password and to
see passwords. Sharing a database with another server needs the right to make databases and to see passwords at both.

Copying needs see, change, import and export. The server's activity log says who did what in which database and table, but never a value, a statement or a password.

## Safety

- Hosts are set by administrators only. The stored password of a host is encrypted, never shown again, and only sent to another address when it is typed anew.
- Bringing over from another host is the one place where a customer names an address. Only public addresses are taken: nothing private, local, of a cloud's inner service, of the
  panel, its nodes or its database hosts, whether written as a name or a number. The name is looked up once and the connection goes to the address that was checked. The password is
  kept encrypted until the work begins, then deleted. PostgreSQL can be fetched encrypted; the way to MySQL and MariaDB is not encrypted, and the page says so.
- Filters and pipelines of MongoDB may not write, look into other databases or run JavaScript.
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
- Imported files have to be UTF-8, or name another character set that is supported with `SET NAMES`. A file has to fit the kind of the database: a file of MySQL does not go into PostgreSQL. Files of SQLite are not read.
- Statements in a file that have no place here, such as `CREATE DATABASE`, `USE` or `GRANT`, are left out, and the page says how many.
- What you import belongs to the user of the database: views, triggers and procedures lose the `DEFINER` of the old place.
- A table without a primary key has to be exported in one go. If that takes too long, the page says so.
- While an export runs, the game may go on writing. Tables are read one after the other, so they can differ by those moments.
- Values longer than 1 MiB can be exported, but not edited in the page.
- What the page says about a file before its import comes from its first 16 MiB.
- The number of rows in the list of tables is the estimate of the database, so it says "about". Below the open table it is counted, up to a limit.

## What leaves your panel

Connections to your own database hosts, and what your own phpMyAdmin fetches. If you allow bringing databases over, also connections to the hosts people name there. Nothing else, and nothing goes to us.

## Remove it

Before you remove it, know what goes with it:

- **The sign-ins of the PostgreSQL, MongoDB and Redis databases.** The databases stay on their hosts and programs go on using them, but the panel forgets
  them: their names, users and passwords. Copy what you need under "Access" first, or delete the databases on the page.
- **All copies**, also locked ones. Download those that matter.
- **Not the users who only read.** They stay on the database hosts and go on working. Delete them on the page first if they should not.

Then:

    blx remove databases-plus

This deletes the exported files, the copies, all lists, the hosts with their passwords and the statements people ran.

If you **switched it off** under Admin, Extensions before removing it, the panel no longer calls it, and all of that stays: the folders
`storage/app/databases-plus` and `storage/app/databases-plus-copies`, the tables whose names begin with `dbplus_` (among them the encrypted passwords of your hosts),
and the lines with `create_dbplus` in the table `migrations`. Switch it on again before you remove it, or delete them yourself.

**Going back to version 1** with `blx undo databases-plus`: the databases of MySQL and MariaDB work as before. Hosts, databases of the other kinds, copies and
plans sleep in the panel's database until you update again; no copies are made meanwhile. If you remove version 1 after that, what version 2 kept stays behind,
as if it had been switched off. So update again before you remove it.

The databases themselves are not touched in any of these cases. If you set up phpMyAdmin, delete `byteprint-signon.php` there and its lines in `config.inc.php`.

## Build it yourself

    blx dev

Tests: `tests/units.php` needs only PHP and `tests/scan.test.mjs` only Node. The others run inside a test panel with a database host and make servers, databases and
people of their own: `php tests/bench.php panel "<name of the host>"`, and the same with `walls` (attacks) and `undo`. Not on a panel people use.

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
