# Changelog

## 2.0.3

- Byteprint is called Bloxent now, and its command `byp` is `blx`. Only the name changes: your settings and your data stay as they are
- The line "Bloxent by Zrzur" stands on every page of this extension and has to stay: without it the extensions of Bloxent stop until it is back. The panel goes on, and nothing is deleted or sent
- A fingerprint of its own shows that the extension is ours
- The first line of a saved Redis or Valkey database carries the new name. Files from before are read as well

## 2.0.2

- Planned copies can be downloaded and brought back on panels whose scheduler runs as root. What an earlier version left closed is opened by itself
- At the bottom of the page stands whose work this is

## 2.0.1

- In Arabic a stored English text or JSON keeps its full stops and brackets in place while it is shown or edited
- "Use in other servers" no longer draws an empty box when the owner has no other server

## 2.0.0

- PostgreSQL, MongoDB and Redis (also Valkey) beside MySQL and MariaDB: hosts under Admin, Database kinds, with a check that says what is wrong
- People make these databases in the panel's own page, each with a user that reaches nothing else, new passwords and removal
- One button for a new database of every kind. The page of this extension is called Database tools, like its entry in the menu
- The desk for each kind: tables, rows and SQL; documents, filters and pipelines; keys, values and commands. Import and export for all of them
- Access ready to copy: command line, address, JDBC, `.env`
- For MySQL and MariaDB too: size, rows and connections now and over 30 days, and closing a connection
- For MySQL and MariaDB too: copies by hand and by plan, with locks, brought back and downloaded
- Users who only read, saved queries, one database for several servers of an owner
- Taking a MySQL, MariaDB or PostgreSQL database over from another host, off until an administrator allows it
- A deleted server leaves nothing on the hosts unnoticed: what a host did not remove is shown to administrators and tried again every hour
- Regular work no longer holds up the schedules of the servers: hosts are asked by the queue in short pieces, and nothing runs where there is nothing to do

## 1.0.1

- Every page of the panel starts faster: the addresses of Databases are only read when somebody asks for them

## 1.0.0

- With Zrzur Bot: a long import, export or copy tells its owner when it ends
- With Plans: changing data, SQL console and size of an import per egg
- No page for a server with a database limit of 0 and no database
- First version: tables and rows, own SQL, import, export, copying and emptying databases, and the way into phpMyAdmin
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
