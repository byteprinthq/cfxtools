# Tools for FiveM

Resources, permissions, people and builds of a FiveM or RedM server, without editing files by hand.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The overview of a FiveM server with its players, build, licence key, resources and warnings](art/page.webp)

This is not an official tool. It is not affiliated with Cfx.re or Rockstar Games.

**Not tried with a real FiveM server.** A real one needs a licence key and accepted terms. It was tested on a real Pterodactyl v2 panel and node with a
pretended server (`tests/fivem.py`) that behaves as the documentation and the source of FXServer describe. Try it first on a server you can afford to
repair.

## What you get

A page "FiveM" on every server that runs FiveM or RedM, and only there:

- **Overview:** players and slots, the build and whether a newer recommended one exists, whether a licence key is set (the key is never shown), and plain
  warnings: no key, wrong port, OneSync off with many slots, a resource that fails to start, with the line of the log.
- **Resources:** all folders, category folders too, with name, version, author and what they need. Start, stop, restart, start with the server, and the
  order. Missing and double resources are named. Install from a GitHub or archive address or upload a zip: you see what is inside before anything changes.
  An update or a removal keeps a safety copy (the last three of each) that you can bring back, with its start line. When
  the Trash extension is there, removed things go into Trash instead: bring them back there and switch "Start with the server" on again.
- **server.cfg stays yours.** Only the lines between the two "cfxtools" marks are written. "Take over the order" comments your lines out and can give the
  file back byte for byte.
- **Permissions** in words ("Alma may kick"). It only ever allows, and takes back only what it added itself, so it cannot lock the owner out.
- **People:** who is there, message, kick, ban with reason and time.
- **Builds:** recommended, optional and latest from the official list, and one step back.
- **Ready made:** a plain start with chat and spawn, the small resource for people, and the parts of Ox, ESX and QBCore, fetched from their own
  repositories when you press, with the licence shown.

In English, Arabic, German, French, Spanish, Russian and Chinese.

Who may not use the console changes files only: the running server learns of it at its next start, and the page says so. While a server is
still starting nothing is sent to it, and the page says that too. A resource you bring back gets its old place in the start order.

## Every feature in pictures

### See what needs attention

The overview shows players and slots, the build, whether a licence key is set and how many resources start. Problems are named in plain words.

![Overview with four figures and two warnings about the licence key and OneSync](art/page.webp)

### Look after your resources

Every folder is listed with version, author and what it needs. Start, stop, restart or remove it. A missing resource is named.

![List of resources with buttons, one of them missing a resource it needs](art/resources.webp)

### Look before you install

Give a GitHub or zip address, or upload a zip. You see what is inside before anything changes on the server.

![Dialog listing two resources found in an uploaded zip, not yet installed](art/add.webp)

### Manage the start list

Lines you wrote yourself are only commented out, and can be given back.

![Dialog that explains how the page takes over the start list of server.cfg](art/order.webp)

### Give permissions in words

Say who may kick, ban or do more, and put people into groups. The page only adds, and takes back only what it added.

![Permission rules and group members written in plain words](art/permissions.webp)

### See who is on

Message or kick a player, and see the bans made here.

![Players on the server with message, kick and ban buttons, and a ban below](art/people.webp)

### Ban with a reason and a time

The person reads the reason.

![Dialog to ban a player with a reason and a length](art/ban.webp)

### Choose the server build

Recommended, optional and latest come from the official list.

![The installed build and the recommended, optional and latest ones](art/versions.webp)

### Start from a ready made set

A plain start, the small resource for people, or the parts of Ox, ESX and QBCore, with the licence shown.

![Cards of the ready made sets with their licences and what they need](art/sets.webp)

### Settings for the administrator

Say which eggs count as this game, how large a resource archive may be and where to ask the game servers.

![Settings of the extension: eggs, largest archive and host name](art/admin.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The same overview in Arabic, laid out from right to left"> <img src="art/phone.webp" width="26%" alt="The overview on a phone">

## With Zrzur Bot

When it is installed, you hear when a build change or ready made set you started is done or failed, and the administrator's rules can announce bans.

## What the plain server cannot do

- Kick, message and ban need the small resource `cfxtl-people` from "Ready made". Its bans are its own file, not txAdmin's. Players see its
  words in the language of `sets locale` (or `set cfxtl_language "de"`), in the seven languages below. It keeps a last good copy of the bans (`bans.good.json`) and uses it when `bans.json`
cannot be read at its start.
- Money, jobs, items and characters belong to your framework (ESX, QBCore, Ox) and are not touched.
- Warnings, whitelists and scheduled restarts are txAdmin's job.
- Names and ids come from `/players.json` with a player token, or from the console command `status` (needs `rconlog`).

## Install

    byp install https://github.com/byteprinthq/cfxtools

You need Pterodactyl v2 with PHP 8.4 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The queue worker of the panel has to run.

## Settings

Admin, Extensions, Tools for FiveM:

| Setting | At the start | |
| --- | --- | --- |
| Eggs of this game | empty | Empty: found by the start command, a tag or feature `fivem` or `redm`, or the name. Otherwise only these eggs |
| Largest download (MB) | 100 | For resources from an address, at most 200 |
| Address of the game servers as the panel sees it | empty | Only when the panel cannot reach the allocation address |

## Rights

Subusers get these one by one: view, resources (start, stop, order), install, permissions, people, builds. Each also needs the panel's own file or
console right that the action uses.

## With Plans

[Plans](https://github.com/byteprinthq/plans) can show the page only on chosen plans, switch off "resources from an address" or "change the build", and
set the download size. Without Plans everything is open.

## What leaves your panel

Only when somebody uses that part:

- `changelogs-live.fivem.net`: the list of builds. `cfx-downloads.akamaized.net` (or `runtime.fivem.net`), as that list names it: the build you choose.
- `api.github.com` and `github.com`: ready made sets and resources from a GitHub address.
- Addresses a person types in: https only, no private networks, with size and time limits.
- Your own game server: `/info.json`, `/dynamic.json` and `/players.json` over plain HTTP.

Nothing is sent to us.

## Remove it

    byp remove cfxtools

The files of your game servers stay, including `.cfxtools` (safety copies) and the marked lines of `server.cfg`.

## Build it yourself

    byp dev

Tests: `bash tests/run.sh <panel>` runs the units, the Lua resource and the panel test on a test panel.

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
