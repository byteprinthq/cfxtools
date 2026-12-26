# Changelog

## 1.0.3

- Every page of the panel starts faster: the addresses of Tools for FiveM are only read when somebody asks for them
- Its hourly tidying only runs when there is something to tidy
- The dialogs no longer make the whole panel slow to update

## 1.0.2

- Each tab is a step the browser's back button takes back, and a link to a tab works while the page is open. Old links stay.
- With Roost 2.4 the tabs stand in one row with the other pages of the game.
- When the list of versions cannot be reached, the last good one is shown.

## 1.0.1

- A resources folder too full to list no longer breaks the page: asking it for a manifest it does not have is answered with nothing (Wings 1.13 answers with a plain error there)

## 1.0.0

- A page "FiveM" on FiveM and RedM servers: overview with plain warnings, resources, permissions, people, builds and ready made sets.
- Safety copies for any folder name, start lines come back with a restore, bans are never written over, words for players in seven languages, Zrzur Bot.
- A restored resource gets its old place in the start order; bans survive an unreadable or unwritable bans.json.
- Tested with a pretended server only, not yet with a real FXServer.
