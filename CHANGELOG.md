# Changelog

Written by release-please from the pull request titles on `main`. The first release is summarized by hand.

## [0.10.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.9.0...v0.10.0) (2027-01-02)


### ⚠ BREAKING CHANGES

* keep viewings without a date and stop imports from inventing one ([#305](https://github.com/MaxRzepkowski/VideTrack/issues/305))

### Features

* correct the date of a viewing in its history ([#307](https://github.com/MaxRzepkowski/VideTrack/issues/307)) ([7d8d0ca](https://github.com/MaxRzepkowski/VideTrack/commit/7d8d0cacdf09d781683eef8238ae6971ee0d4a39))
* keep viewings without a date and stop imports from inventing one ([#305](https://github.com/MaxRzepkowski/VideTrack/issues/305)) ([572b078](https://github.com/MaxRzepkowski/VideTrack/commit/572b0786f333690bfd25f6cd93d661067beb16a2))
* mark the earlier episodes along with the one you are at ([#309](https://github.com/MaxRzepkowski/VideTrack/issues/309)) ([001d890](https://github.com/MaxRzepkowski/VideTrack/commit/001d890e84b0b99e1a8e86462f94e34e65fb4fee))


### Bug Fixes

* make type badges easier to read and match the action colours ([#308](https://github.com/MaxRzepkowski/VideTrack/issues/308)) ([75a9ba5](https://github.com/MaxRzepkowski/VideTrack/commit/75a9ba584ebd2b6a1f569fd58eed9e693d354354))

## [0.9.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.8.0...v0.9.0) (2026-12-30)


### Features

* explore comic characters from issue portraits and refresh individual issues ([dab0e79](https://github.com/MaxRzepkowski/VideTrack/commit/dab0e795d7de99a6a284ef7af03199d9190fda92))
* fetch Comic Vine issue details and batch cover requests ([d7dc439](https://github.com/MaxRzepkowski/VideTrack/commit/d7dc439f20734c42d8e106fa30fb399ee1d03a43))
* preserve comic overview headings and links and group creators by role ([e7ce243](https://github.com/MaxRzepkowski/VideTrack/commit/e7ce243db5a4e5ef02002234db18c15313121bed))
* show comic issues in the calendar and send release alerts ([5a2fc19](https://github.com/MaxRzepkowski/VideTrack/commit/5a2fc192a94e8b7ac9c0c3df15f8f3b4beb1a52a))
* track comic issues and rereads while preserving reading history ([52915d9](https://github.com/MaxRzepkowski/VideTrack/commit/52915d9666459bed282c225ec6ecd1b07f93ab9d))


### Bug Fixes

* fit controls on narrow screens and keep keyboard focus in watch history ([#298](https://github.com/MaxRzepkowski/VideTrack/issues/298)) ([22667b0](https://github.com/MaxRzepkowski/VideTrack/commit/22667b0c571b9c98c9c26dd0d26b5c05384af07b))
* keep broadcasts on the viewer’s calendar day and use episode runtimes in iCalendar ([#295](https://github.com/MaxRzepkowski/VideTrack/issues/295)) ([59a741a](https://github.com/MaxRzepkowski/VideTrack/commit/59a741a77a74c734e682ada7413e8f755223e97f))
* keep watched episodes with symbol-only titles in their seasons ([#289](https://github.com/MaxRzepkowski/VideTrack/issues/289)) ([2d70f26](https://github.com/MaxRzepkowski/VideTrack/commit/2d70f26c3ed2ec633a7032009c3a3aa5c8b53b0f))
* preserve diary dates across time zones and verify history after retries ([#301](https://github.com/MaxRzepkowski/VideTrack/issues/301)) ([19ed406](https://github.com/MaxRzepkowski/VideTrack/commit/19ed406d2c592724761ae5720bc3e51966452794))
* preserve earlier comic readings and keep issue pages in sync with the catalog ([0705c85](https://github.com/MaxRzepkowski/VideTrack/commit/0705c851bd61f4a18db2ef1f8f0d90a99abe791b))
* recover from translation failures, stop expired device checks and protect drafts during updates ([#297](https://github.com/MaxRzepkowski/VideTrack/issues/297)) ([fc5dc17](https://github.com/MaxRzepkowski/VideTrack/commit/fc5dc17743b394b9cfb0b3997bcc845b5e1458da))
* respect viewer time zones and keep reading totals consistent ([#294](https://github.com/MaxRzepkowski/VideTrack/issues/294)) ([2c854f7](https://github.com/MaxRzepkowski/VideTrack/commit/2c854f775d1ebadaf5518e4274dd250d403dac13))
* resume catalog refreshes and release alerts without replaying completed tasks ([#292](https://github.com/MaxRzepkowski/VideTrack/issues/292)) ([71e0902](https://github.com/MaxRzepkowski/VideTrack/commit/71e0902f32f25118e05bb7b519ff18f799429906))
* search and sort by translated titles and reduce reads on list changes ([#296](https://github.com/MaxRzepkowski/VideTrack/issues/296)) ([5f7cee7](https://github.com/MaxRzepkowski/VideTrack/commit/5f7cee708ced7d46c1742271c8d4a9abaf58b04e))
* show standalone comic writer credits and corrected issue numbers ([93a645f](https://github.com/MaxRzepkowski/VideTrack/commit/93a645f04b092fc633e6ef49c078b9546fc626d5))
* skip started titles, count film roles once and hide unavailable suggestion sorts ([#299](https://github.com/MaxRzepkowski/VideTrack/issues/299)) ([62a0136](https://github.com/MaxRzepkowski/VideTrack/commit/62a01366874adfdb7b2284ffb5902e548b0da785))
* translate comic issue tracking and clarify webhook setup and notification upgrades ([#293](https://github.com/MaxRzepkowski/VideTrack/issues/293)) ([61a9d52](https://github.com/MaxRzepkowski/VideTrack/commit/61a9d529dbe9003c9e0466f817d8e954512f2655))
* use only wide, high-resolution photos for comic issue backdrops ([96c2a5c](https://github.com/MaxRzepkowski/VideTrack/commit/96c2a5c3c90f469641b96e0ece758d24efdf57d9))

## [0.8.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.7.0...v0.8.0) (2026-12-28)


### ⚠ BREAKING CHANGES

* keep pending notifications on the selected channel and delivery schedule ([#285](https://github.com/MaxRzepkowski/VideTrack/issues/285))
* keep status changes on the selected completion and reject conflicting progress updates ([#271](https://github.com/MaxRzepkowski/VideTrack/issues/271))
* list the people behind a release by name in the API

### Features

* archive withdrawn episodes and move their history to another episode ([397feeb](https://github.com/MaxRzepkowski/VideTrack/commit/397feeb3616c5f0735a7007224a033c5555b3cd3))
* filter API search by type and update a list without resending every field ([#248](https://github.com/MaxRzepkowski/VideTrack/issues/248)) ([505b6e2](https://github.com/MaxRzepkowski/VideTrack/commit/505b6e2dace52a5d10818ff82ae4d9cd0bf64407))
* name series premieres and finales in notification headlines ([3b0deae](https://github.com/MaxRzepkowski/VideTrack/commit/3b0deaee7d47b6a72c47d03a42deedd1a743143a))
* notify viewers when watched episodes leave the catalog ([026b1c4](https://github.com/MaxRzepkowski/VideTrack/commit/026b1c42576ebb66b04963676f176152aaf260fb))
* return the user's state with every title in API responses ([#246](https://github.com/MaxRzepkowski/VideTrack/issues/246)) ([b69b718](https://github.com/MaxRzepkowski/VideTrack/commit/b69b7187eaa76c1d278b932c620f4eee20444bbf))


### Bug Fixes

* announce search results, saves and new tokens to screen readers ([#234](https://github.com/MaxRzepkowski/VideTrack/issues/234)) ([141fc79](https://github.com/MaxRzepkowski/VideTrack/commit/141fc79a9feaa18ad06c4cfcb3521af65854f4e2))
* bring translations up to date in 13 languages ([#287](https://github.com/MaxRzepkowski/VideTrack/issues/287)) ([fcd4f06](https://github.com/MaxRzepkowski/VideTrack/commit/fcd4f063bfc14beb8dd236d4a874e86e9ec79c1e))
* confirm before connecting a login and disconnect logins on password reset ([#220](https://github.com/MaxRzepkowski/VideTrack/issues/220)) ([7567d1e](https://github.com/MaxRzepkowski/VideTrack/commit/7567d1ed6ea32355df1efefa1a8e477f63ff1879))
* count an episode as out on your own day, as the calendar does ([1c5149e](https://github.com/MaxRzepkowski/VideTrack/commit/1c5149ebeb1488cd13ff2c9c60ff6c62304f65ca))
* count down to the viewer's day and report failed saves ([858beb3](https://github.com/MaxRzepkowski/VideTrack/commit/858beb323d334ee9bb3acf630097e6dc6867b7dd))
* count sign-in attempts per IPv6 network, not per address ([#214](https://github.com/MaxRzepkowski/VideTrack/issues/214)) ([983a120](https://github.com/MaxRzepkowski/VideTrack/commit/983a120065f5af829fe70450f4f496178e71a969))
* fetch air times for an episode exactly two weeks away ([37c4e56](https://github.com/MaxRzepkowski/VideTrack/commit/37c4e566d737925ff39a1a4490f13f1d94841488))
* follow an episode TMDB moves to another season or to specials ([a34aa20](https://github.com/MaxRzepkowski/VideTrack/commit/a34aa20bb3497f8e962a3000e4276e9d9d0d586c))
* give every settings form the same fields, buttons and save message ([5ccbb29](https://github.com/MaxRzepkowski/VideTrack/commit/5ccbb29530bfb5fd9ad27151163853add5b9ff34))
* give followed creator syncs time to finish ([9e67c46](https://github.com/MaxRzepkowski/VideTrack/commit/9e67c46a1644e58777a8cc00f77a7f14766a5000))
* give the calendar and dashboard buttons the shared shape ([6137a4d](https://github.com/MaxRzepkowski/VideTrack/commit/6137a4d9f15e53a379d867623fca6ffb09f33132))
* hold the webhook limit when two are added at once ([c6eae32](https://github.com/MaxRzepkowski/VideTrack/commit/c6eae32b8439ecf4b699ba62d20a479619cb033c))
* honor CHECK_FOR_UPDATES=off and reject unusable scrobble numbers ([846e1a6](https://github.com/MaxRzepkowski/VideTrack/commit/846e1a6606fc00215b38ddf3c37605078a87b13f))
* judge suggestions and upcoming windows by the freshest dates ([#228](https://github.com/MaxRzepkowski/VideTrack/issues/228)) ([3b81887](https://github.com/MaxRzepkowski/VideTrack/commit/3b8188739d718b6fed4a5a0cd7583e6db7fdfe34))
* keep a list private unless an edited backup says it is public ([bff915d](https://github.com/MaxRzepkowski/VideTrack/commit/bff915d4d29d6fdd0bbc5a37f190518891204c1a))
* keep a title from pinging a channel through Apprise ([a6be67c](https://github.com/MaxRzepkowski/VideTrack/commit/a6be67c549ccc4d0bf47ffb427e49f731d5eb6b9))
* keep digests from pinging everyone and token pages out of browser history ([#217](https://github.com/MaxRzepkowski/VideTrack/issues/217)) ([e5821c6](https://github.com/MaxRzepkowski/VideTrack/commit/e5821c6ebdb5a235bf78a864489239f7d2363717))
* keep each episode's air time on its own date ([#225](https://github.com/MaxRzepkowski/VideTrack/issues/225)) ([b74b732](https://github.com/MaxRzepkowski/VideTrack/commit/b74b732fd1d33e850d1651569f9409888eb200ba))
* keep episode identity across restores, playback reports and calendar feeds ([d866dc2](https://github.com/MaxRzepkowski/VideTrack/commit/d866dc2e59eaaa561796bbb4c69f4f37be1802bb))
* keep existing memberships when creating a list from a title or creator ([5dced44](https://github.com/MaxRzepkowski/VideTrack/commit/5dced443822be834bad486123ef1c57463a2aace))
* keep focus and announce changes after writes ([#231](https://github.com/MaxRzepkowski/VideTrack/issues/231)) ([1d8c7fb](https://github.com/MaxRzepkowski/VideTrack/commit/1d8c7fbb0d5def25aefb13140a167c88a7809d22))
* keep focus on the page after saving or removing ([#232](https://github.com/MaxRzepkowski/VideTrack/issues/232)) ([7b749f4](https://github.com/MaxRzepkowski/VideTrack/commit/7b749f469e9d1dd97e6c74b96f75da59f1ddec85))
* keep keyboard focus visible and in place ([#230](https://github.com/MaxRzepkowski/VideTrack/issues/230)) ([931ef77](https://github.com/MaxRzepkowski/VideTrack/commit/931ef773880ea571243c03f42d64d284550304b9))
* keep pending notifications on the selected channel and delivery schedule ([#285](https://github.com/MaxRzepkowski/VideTrack/issues/285)) ([879627f](https://github.com/MaxRzepkowski/VideTrack/commit/879627f0f95ef418881ad9a48645c29b2b71f256))
* keep phone layouts on one line ([#196](https://github.com/MaxRzepkowski/VideTrack/issues/196)) ([425a96a](https://github.com/MaxRzepkowski/VideTrack/commit/425a96a451d262ec2340923e7a6fd133993fbec0))
* keep rewatches, finished books and specials-only shows consistent across the API ([#198](https://github.com/MaxRzepkowski/VideTrack/issues/198)) ([8dbeaaf](https://github.com/MaxRzepkowski/VideTrack/commit/8dbeaaf6ee58effccd0406c83c273494f256cb3f))
* keep status changes on the selected completion and reject conflicting progress updates ([#271](https://github.com/MaxRzepkowski/VideTrack/issues/271)) ([828ca55](https://github.com/MaxRzepkowski/VideTrack/commit/828ca5553ca7291b8a8a86e0c0d1d5a1d5f789b2))
* keep the address bar and Back working on the API and webhook pages over plain HTTP ([#215](https://github.com/MaxRzepkowski/VideTrack/issues/215)) ([a847475](https://github.com/MaxRzepkowski/VideTrack/commit/a8474754fc2e2ce42f76a1ce88b4e29ac18554da))
* keep the catalog refresh and release pings going past one failure ([3b2fb52](https://github.com/MaxRzepkowski/VideTrack/commit/3b2fb52547b4cd684db23bc77b0715b4a7665ac5))
* keep the cursor in the search box when you open the search page ([#249](https://github.com/MaxRzepkowski/VideTrack/issues/249)) ([a926186](https://github.com/MaxRzepkowski/VideTrack/commit/a9261862880fbc9ccf3defcd40ff325e8feb3cb5))
* keep valid upgrade snapshots when the disk fills up ([#288](https://github.com/MaxRzepkowski/VideTrack/issues/288)) ([b0b7167](https://github.com/MaxRzepkowski/VideTrack/commit/b0b71679ca1ed446a8a627a6dbb8604c77233c9d))
* keep watch history on the right episode when TMDB renumbers episodes or seasons ([bcf70fd](https://github.com/MaxRzepkowski/VideTrack/commit/bcf70fd53311f108192530a6e78452d3f9d85cbd))
* lay out related pages the same way ([#265](https://github.com/MaxRzepkowski/VideTrack/issues/265)) ([9df5fca](https://github.com/MaxRzepkowski/VideTrack/commit/9df5fca7af80e227c7df50cdee54fcd47559a3a4))
* list the people behind a release by name in the API ([a2388c0](https://github.com/MaxRzepkowski/VideTrack/commit/a2388c088733ab10ea9896acb31c4823b8761560))
* log a scrobble of a title its provider dropped without retrying it ([c66e0bb](https://github.com/MaxRzepkowski/VideTrack/commit/c66e0bbcb99a9a78d7c9f250fbec0ec28fbb10cc))
* make the makers chart one Tab stop and walk the map by ranking ([#245](https://github.com/MaxRzepkowski/VideTrack/issues/245)) ([7121b54](https://github.com/MaxRzepkowski/VideTrack/commit/7121b54872ee8943fa2a64b66c128b33bceec10b))
* name and describe controls for screen readers ([#233](https://github.com/MaxRzepkowski/VideTrack/issues/233)) ([020a4eb](https://github.com/MaxRzepkowski/VideTrack/commit/020a4ebe5e51c774805fcc935bdc78bd534fafc0))
* open the notifications list when a stored event lost its name ([b902f4d](https://github.com/MaxRzepkowski/VideTrack/commit/b902f4d03eacfe837869953d4962286a41156b94))
* preserve history and profile cursors when imports resume ([#282](https://github.com/MaxRzepkowski/VideTrack/issues/282)) ([756fd97](https://github.com/MaxRzepkowski/VideTrack/commit/756fd97dc30754f2031c06b5c1e7d6efe360b11f))
* preserve recorded minutes and pages when saving history without changes ([fa03767](https://github.com/MaxRzepkowski/VideTrack/commit/fa03767dd862a971ed68de573cb7ca953f7adb1c))
* preserve repeated plays, open attempts and dates when restoring a backup ([450992f](https://github.com/MaxRzepkowski/VideTrack/commit/450992f9eaf14ce20053fe11e62b4c03283b869b))
* preserve viewing history and reading progress when devices retry or report late ([#283](https://github.com/MaxRzepkowski/VideTrack/issues/283)) ([0ed90d3](https://github.com/MaxRzepkowski/VideTrack/commit/0ed90d3a4c5b40416485f4e5ed60af28763f4e6d))
* protect restored data and resume interrupted nightly backups ([#284](https://github.com/MaxRzepkowski/VideTrack/issues/284)) ([43e8163](https://github.com/MaxRzepkowski/VideTrack/commit/43e8163325a01f86ac4c1d069cf34dcec2bc47f1))
* reach hints from the keyboard, wrap text and raise contrast ([#243](https://github.com/MaxRzepkowski/VideTrack/issues/243)) ([be6e3b0](https://github.com/MaxRzepkowski/VideTrack/commit/be6e3b039d7e8c20370320ef54a315ac47ae4589))
* read a blank environment variable as its default ([6c5aa83](https://github.com/MaxRzepkowski/VideTrack/commit/6c5aa83cc8449296ad7762f5a95482453c8de591))
* read dates from imports and services without guessing ([#255](https://github.com/MaxRzepkowski/VideTrack/issues/255)) ([97094c2](https://github.com/MaxRzepkowski/VideTrack/commit/97094c22e397f27b626d4ba9934c0308e1a5542e))
* read game time from Yamtrack exports in full ([0deea53](https://github.com/MaxRzepkowski/VideTrack/commit/0deea5342a9b7d55c8680eccd1f27cefeda17692))
* read ratings written with a decimal comma ([13b6558](https://github.com/MaxRzepkowski/VideTrack/commit/13b655839e2198663f8693573a084805ff9a79f0))
* refuse to delete the instance's only administrator ([#223](https://github.com/MaxRzepkowski/VideTrack/issues/223)) ([a71f237](https://github.com/MaxRzepkowski/VideTrack/commit/a71f237cecf8155e8ea465f67573217670ee55c2))
* restore preferences independently and keep choices for disabled modules ([5cf4b33](https://github.com/MaxRzepkowski/VideTrack/commit/5cf4b33bc61da83053c567ef326deefa977224dc))
* restore two lists of the same title as two lists ([7de54ba](https://github.com/MaxRzepkowski/VideTrack/commit/7de54ba00b05e4ac95bdafdc81c7317e313fd515))
* retire missing episodes when saving a newly listed episode ([7a4c8e3](https://github.com/MaxRzepkowski/VideTrack/commit/7a4c8e3fa0261b5eb22d00c337cad8c7faf42faf))
* return empty maps in API responses as {} instead of [] ([0e59246](https://github.com/MaxRzepkowski/VideTrack/commit/0e59246cde0a50973eebdbe637925a0ffc19b4c4))
* right-click a show in progress to log its next episode ([#200](https://github.com/MaxRzepkowski/VideTrack/issues/200)) ([9817352](https://github.com/MaxRzepkowski/VideTrack/commit/98173526e4b8d6f037fa0ffbc8e7c0b265fd8d95))
* say when filters match nothing and when a click does not go through ([#262](https://github.com/MaxRzepkowski/VideTrack/issues/262)) ([cb149d5](https://github.com/MaxRzepkowski/VideTrack/commit/cb149d5df3154d92388ebe20bd397f5e3052a1ab))
* send e-mail notifications only to the account's own address ([#221](https://github.com/MaxRzepkowski/VideTrack/issues/221)) ([78af068](https://github.com/MaxRzepkowski/VideTrack/commit/78af0686f3778aa816ce3cb8e16bd0dc114ec5c7))
* send each daily digest once and keep what arrives while it goes out ([07e0589](https://github.com/MaxRzepkowski/VideTrack/commit/07e05894e3e6b64be3c3c3a8a012ab55b27a9b15))
* shorten the import and tracking descriptions ([86bb72e](https://github.com/MaxRzepkowski/VideTrack/commit/86bb72ee5595418f3a43339bbcecf76cdd363956))
* show a sample delivery in the log as soon as it is sent ([054eebf](https://github.com/MaxRzepkowski/VideTrack/commit/054eebff9bac3bd9a34e4df25ba6bb25d565be2a))
* show languages, counts and ratings in the reader's language ([#261](https://github.com/MaxRzepkowski/VideTrack/issues/261)) ([f301c19](https://github.com/MaxRzepkowski/VideTrack/commit/f301c190777a0d19ca28106ea3b889951bbc89d8))
* show the search shortcut hints without a background ([#201](https://github.com/MaxRzepkowski/VideTrack/issues/201)) ([3cc8646](https://github.com/MaxRzepkowski/VideTrack/commit/3cc86463f11580114abe682f2e635e10cc84260d))
* show timed episodes on the day they air for you ([#226](https://github.com/MaxRzepkowski/VideTrack/issues/226)) ([c252b81](https://github.com/MaxRzepkowski/VideTrack/commit/c252b813805d1a28e6cc869258bc2b5edb0bcd6a))
* sign in and reset passwords whatever the case of the e-mail address ([#222](https://github.com/MaxRzepkowski/VideTrack/issues/222)) ([7888225](https://github.com/MaxRzepkowski/VideTrack/commit/788822521cbb894d45192ce460c4b6ad81fd25a1))
* sort Up Next, progress and genres by the alphabet of your language ([45a8b61](https://github.com/MaxRzepkowski/VideTrack/commit/45a8b61cca88e4884602cee3f6e43d5468935f2c))
* stop a late search from pulling you back to the search page ([#229](https://github.com/MaxRzepkowski/VideTrack/issues/229)) ([b6c202c](https://github.com/MaxRzepkowski/VideTrack/commit/b6c202cd511bf3df791602a22b7aa50204d2a8e4))
* stop an account backup from holding up other writes ([#202](https://github.com/MaxRzepkowski/VideTrack/issues/202)) ([1528847](https://github.com/MaxRzepkowski/VideTrack/commit/1528847e813a09c334aa010ab8ff948d04b3720b))
* stop an import whose service keeps sending the same page ([28b48d2](https://github.com/MaxRzepkowski/VideTrack/commit/28b48d2de4c7a05a3f829270e068aec6cf5110d5))
* stop push notifications in a browser after signing out ([#218](https://github.com/MaxRzepkowski/VideTrack/issues/218)) ([48bd29b](https://github.com/MaxRzepkowski/VideTrack/commit/48bd29b07d5e2e7306fed99d613fd79459bed21e))
* stop repeating an episode after its notification was deleted ([2701dc0](https://github.com/MaxRzepkowski/VideTrack/commit/2701dc0b8a29d15997bc2394c06f4ccf32bf6e57))
* structure pages and name repeated buttons for screen readers ([#235](https://github.com/MaxRzepkowski/VideTrack/issues/235)) ([113b80c](https://github.com/MaxRzepkowski/VideTrack/commit/113b80c641407d6e46e45a7bb9cdb2665a459609))
* tell again when a date or show status changes back ([#227](https://github.com/MaxRzepkowski/VideTrack/issues/227)) ([a7320c8](https://github.com/MaxRzepkowski/VideTrack/commit/a7320c8017934f0cdbb5810f9fc011fe6568a0e9))
* tell refusals, outages and missing titles apart for more services ([#254](https://github.com/MaxRzepkowski/VideTrack/issues/254)) ([b340a2c](https://github.com/MaxRzepkowski/VideTrack/commit/b340a2ceeec4bbaafe9d9dcec511c82863aff99b))
* translate task summaries, provider failures and import labels ([f1c7702](https://github.com/MaxRzepkowski/VideTrack/commit/f1c7702ccdc21d2d347928b1deb299e313928d91))
* turn channels and webhooks on and off with the save button ([1dc446d](https://github.com/MaxRzepkowski/VideTrack/commit/1dc446d38bfd9bb10e433f02b9904dd584e5389e))
* use American spelling in the interface and the docs ([7117f3f](https://github.com/MaxRzepkowski/VideTrack/commit/7117f3f61dad7b11981446224afa9fb105a06f4e))
* use the right grammatical forms in Polish labels ([854e5c0](https://github.com/MaxRzepkowski/VideTrack/commit/854e5c0c01a97506cee206cbc9e868f0f2dcebee))
* wait out a busy provider in collection, creator and trending tasks ([673eee6](https://github.com/MaxRzepkowski/VideTrack/commit/673eee6080e64729fd947268e375bb77fe0bee0f))


### Performance

* speed up the dashboard counters and the command palette ([#260](https://github.com/MaxRzepkowski/VideTrack/issues/260)) ([8bd2caa](https://github.com/MaxRzepkowski/VideTrack/commit/8bd2caaf47ad6636e3dcae22c4cb0af36ace118f))
* stop asking the provider for the runtime of a stored title ([bcf3e2d](https://github.com/MaxRzepkowski/VideTrack/commit/bcf3e2df9e6a552b6529a8ec6c8ba0271cc22485))


### Dependencies

* bump @lucide/vue from 1.94.0 to 1.96.0 in the production group ([#278](https://github.com/MaxRzepkowski/VideTrack/issues/278)) ([52fdbcf](https://github.com/MaxRzepkowski/VideTrack/commit/52fdbcfa077c6e56de2df6c5b233b06c5afbbcb7))
* bump node from `6bd9ab4` to `86e5f87` in /docker/prod in the base-images group ([#206](https://github.com/MaxRzepkowski/VideTrack/issues/206)) ([7d8bedd](https://github.com/MaxRzepkowski/VideTrack/commit/7d8bedd82e7528204d3373c46f6513f6f5e00172))
* bump node from `86e5f87` to `5f34ae8` in /docker/prod in the base-images group ([#236](https://github.com/MaxRzepkowski/VideTrack/issues/236)) ([96d3bb8](https://github.com/MaxRzepkowski/VideTrack/commit/96d3bb841c19855a62957be87770bee7e5503990))
* bump the base-images group in /docker/prod with 2 updates ([#272](https://github.com/MaxRzepkowski/VideTrack/issues/272)) ([dab86ed](https://github.com/MaxRzepkowski/VideTrack/commit/dab86ed74b998bf405132bf65b464c5289f19873))
* bump the production group with 2 updates ([#209](https://github.com/MaxRzepkowski/VideTrack/issues/209)) ([3d2d3b3](https://github.com/MaxRzepkowski/VideTrack/commit/3d2d3b3e323b3991411343a6a0df1783ea436108))
* bump the production group with 2 updates ([#238](https://github.com/MaxRzepkowski/VideTrack/issues/238)) ([23b21f2](https://github.com/MaxRzepkowski/VideTrack/commit/23b21f2f65d7d345a9265c02fde1a507a464d1d3))
* bump the production group with 2 updates ([#275](https://github.com/MaxRzepkowski/VideTrack/issues/275)) ([5bcdad6](https://github.com/MaxRzepkowski/VideTrack/commit/5bcdad621a504dea72b0ac03a3a339523292ddb4))
* bump the production group with 4 updates ([#212](https://github.com/MaxRzepkowski/VideTrack/issues/212)) ([84d0196](https://github.com/MaxRzepkowski/VideTrack/commit/84d0196295dee9d59f072845cf7605be12379137))
* bump the production group with 4 updates ([#242](https://github.com/MaxRzepkowski/VideTrack/issues/242)) ([40383d5](https://github.com/MaxRzepkowski/VideTrack/commit/40383d5373fabca6a84ab638ad2d1bf31d894537))
* bump the vue-and-inertia group with 3 updates ([#276](https://github.com/MaxRzepkowski/VideTrack/issues/276)) ([885eb7c](https://github.com/MaxRzepkowski/VideTrack/commit/885eb7cea258d2526ae2f2388a0f700ba712db2b))
* update egulias/email-validator to 4.0.7 for two security fixes ([#286](https://github.com/MaxRzepkowski/VideTrack/issues/286)) ([9825825](https://github.com/MaxRzepkowski/VideTrack/commit/9825825d853be005394ca521f07805ab2834f10f))
* update Laravel and phpseclib for their security fixes ([#199](https://github.com/MaxRzepkowski/VideTrack/issues/199)) ([ef6e385](https://github.com/MaxRzepkowski/VideTrack/commit/ef6e3852fd357a1a4e1cd586e86a5004bf37a937))
* update league/commonmark to 2.11.1 for its security fix ([#247](https://github.com/MaxRzepkowski/VideTrack/issues/247)) ([8660137](https://github.com/MaxRzepkowski/VideTrack/commit/86601374c36bd1edc6feac3bb599d4e7328d178c))
* update league/commonmark to 2.12.0 for its security fix ([#281](https://github.com/MaxRzepkowski/VideTrack/issues/281)) ([79e0a2a](https://github.com/MaxRzepkowski/VideTrack/commit/79e0a2a8238b9f33c132702efdf3077cbcaa6d39))
* update nesbot/carbon to 3.17.0 for its security fixes ([#263](https://github.com/MaxRzepkowski/VideTrack/issues/263)) ([f3b621f](https://github.com/MaxRzepkowski/VideTrack/commit/f3b621fae5bae42278f81db96f6f99735c9c0df5))
* update phpseclib to 4.0.5 for its security fixes ([#244](https://github.com/MaxRzepkowski/VideTrack/issues/244)) ([5411ee5](https://github.com/MaxRzepkowski/VideTrack/commit/5411ee5e74db32e317c31616dbb760746057567f))
* update pki-framework to 1.6.5 for its security fix ([#252](https://github.com/MaxRzepkowski/VideTrack/issues/252)) ([51f840e](https://github.com/MaxRzepkowski/VideTrack/commit/51f840e8410742443c1c3e3f70c08dd95fb1054e))
* update Symfony and Guzzle for their security fixes ([#219](https://github.com/MaxRzepkowski/VideTrack/issues/219)) ([9c34bad](https://github.com/MaxRzepkowski/VideTrack/commit/9c34bad635a572125b0bf16c4db93cfe523705a3))
* update the image to PHP 8.5.14 and FrankenPHP 1.14.2 ([#224](https://github.com/MaxRzepkowski/VideTrack/issues/224)) ([730bbc1](https://github.com/MaxRzepkowski/VideTrack/commit/730bbc157b67cd34d5b422dcbe876f50794983c8))

## [0.7.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.6.0...v0.7.0) (2026-12-08)


### ⚠ BREAKING CHANGES

* one status model for every title type ([#192](https://github.com/MaxRzepkowski/VideTrack/issues/192))
* page list positions on the server

### Features

* count plays skipped as duplicates separately in the import summary ([561ce41](https://github.com/MaxRzepkowski/VideTrack/commit/561ce411d9102eff52bc33ac67f109a29bb26ad2))
* find titles by their IMDb, TVDB, Wikidata or other ids in the API and for AI assistants ([5a88b7a](https://github.com/MaxRzepkowski/VideTrack/commit/5a88b7a3908e4303818d1a7abd7921cd651c224e))
* give every title its ids at other services in the API and to AI assistants ([1b0f6f7](https://github.com/MaxRzepkowski/VideTrack/commit/1b0f6f72ccdbdee181abb94e49b99dc0d2c88415))
* keep the id a title was found by among its ids ([dcbbc1c](https://github.com/MaxRzepkowski/VideTrack/commit/dcbbc1c90fffadef3e6e95e91da44261adb7ef9d))
* list a collection's parts in the API and to AI assistants ([2979e2b](https://github.com/MaxRzepkowski/VideTrack/commit/2979e2bf3aa0d27951e55c99a7d51de47ca9c6ea))
* list a person's, company's or network's titles in the API and to AI assistants ([eb5c853](https://github.com/MaxRzepkowski/VideTrack/commit/eb5c853e0474d9f8233566f23da9c2830624fe50))
* list each title once in the API history ([e4dbe12](https://github.com/MaxRzepkowski/VideTrack/commit/e4dbe12b3c123b8d40ce1d81df5e6eab9a393f13))
* move About into Settings and say whether the instance runs the newest version ([2062a83](https://github.com/MaxRzepkowski/VideTrack/commit/2062a830ee4833835c6040651ff6ce4ca023a97c))
* notify when a show's coming episodes move or leave the schedule ([06709be](https://github.com/MaxRzepkowski/VideTrack/commit/06709be78e3280e574c7944bf35b707cf8c5ce54))
* notify when an upcoming title takes a new name ([46c0dac](https://github.com/MaxRzepkowski/VideTrack/commit/46c0dac427222541aef447ccb675025d7cca47d8))
* offer a rating for books and games finished on the dashboard ([1595b00](https://github.com/MaxRzepkowski/VideTrack/commit/1595b00e76f5acf4bb75090181328e55da3d46e2))
* one status model for every title type ([#192](https://github.com/MaxRzepkowski/VideTrack/issues/192)) ([7b44b42](https://github.com/MaxRzepkowski/VideTrack/commit/7b44b422ab548ae1a950620002d3e46a4371f7a7))
* page list positions on the server ([575377f](https://github.com/MaxRzepkowski/VideTrack/commit/575377fcec699ad90fc923b59d5335148391b957))
* read the whole history of a show or season through the API ([3f9b0f0](https://github.com/MaxRzepkowski/VideTrack/commit/3f9b0f00768547949b5d44a06e6055bc21339ba2))
* show a title's cast and crew in the API and to AI assistants ([f969c14](https://github.com/MaxRzepkowski/VideTrack/commit/f969c140b782d7362dda48a6965f0ab9cb10ef3c))
* show AI assistants a title's poster and backdrop ([31719d1](https://github.com/MaxRzepkowski/VideTrack/commit/31719d1e1fcd5d3a6d04fa3b3450f3d600b02a04))
* show AI assistants the poster and backdrop of titles they look up ([cd46507](https://github.com/MaxRzepkowski/VideTrack/commit/cd465078731c1bd07185ddf5e0d713bacd96d2cf))
* show what changed on the instance since last week and when a new version is out ([#168](https://github.com/MaxRzepkowski/VideTrack/issues/168)) ([b601e16](https://github.com/MaxRzepkowski/VideTrack/commit/b601e16f6874eb1376db23101b0e60570f0123d3))
* tell followers when a collection disappears from its data source ([246fe66](https://github.com/MaxRzepkowski/VideTrack/commit/246fe662dce121c61ba4fe08e445485bf12328ba))


### Bug Fixes

* bring translations up to date ([607d9db](https://github.com/MaxRzepkowski/VideTrack/commit/607d9dbbc5cc6ce297714ee77e6097386a2a95b8))
* clear files left behind by imports that never finished ([bc5f3f1](https://github.com/MaxRzepkowski/VideTrack/commit/bc5f3f14988d6c779eee4a80bd3dfbc9a5e2b998))
* date late-processed scrobbles at the moment they arrived ([#182](https://github.com/MaxRzepkowski/VideTrack/issues/182)) ([0886b89](https://github.com/MaxRzepkowski/VideTrack/commit/0886b896cbdf44202285112c67fb82c770e2814b))
* describe the on-hold and dropped tracking rows for every kind of title ([138a341](https://github.com/MaxRzepkowski/VideTrack/commit/138a341e98cb9662c1fffb129bacb5832ef01c2c))
* import GOG Galaxy games with play time as played once, as Steam does ([b386fe0](https://github.com/MaxRzepkowski/VideTrack/commit/b386fe0332d1cc9b921b42b0e8c5caf42b6b83b4))
* keep a Wikidata outage from clearing a title's relations ([2017fce](https://github.com/MaxRzepkowski/VideTrack/commit/2017fce1508618d4076001942fa8ebd7520f218e))
* keep imports from undoing what you change on dropped titles ([#194](https://github.com/MaxRzepkowski/VideTrack/issues/194)) ([80e24bc](https://github.com/MaxRzepkowski/VideTrack/commit/80e24bc95783438962447137dab4cada5ed7e896))
* keep the events you hid from the calendar in the account backup ([0c59f8a](https://github.com/MaxRzepkowski/VideTrack/commit/0c59f8abce31ca1418053989cac290c3a234fbe4))
* lead /lists to your lists on your profile instead of a second copy of the page ([dfcc8ce](https://github.com/MaxRzepkowski/VideTrack/commit/dfcc8ce0c5f60174fd4081846a68a1dcb971fd2d))
* list watched shows and seasons in the API library history ([528d5aa](https://github.com/MaxRzepkowski/VideTrack/commit/528d5aa5997fbe758301c836b0e6fcacf395b5c0))
* mark each profile history entry as completed or dropped ([#193](https://github.com/MaxRzepkowski/VideTrack/issues/193)) ([a30fde4](https://github.com/MaxRzepkowski/VideTrack/commit/a30fde47de90ab48dbfeadff5fe38e884dcccb95))
* point the import page to Integrations, where service accounts are connected ([e1a493c](https://github.com/MaxRzepkowski/VideTrack/commit/e1a493c91a0655ca6a49c90b91b9631c083b6a09))
* reach each card with a single Tab stop ([c750105](https://github.com/MaxRzepkowski/VideTrack/commit/c7501056936f11bbbe958343e378d66ac99ce726))
* send release-change notifications when a title is refreshed by hand ([#183](https://github.com/MaxRzepkowski/VideTrack/issues/183)) ([2884d36](https://github.com/MaxRzepkowski/VideTrack/commit/2884d3617c5d08bd4162554e1057b5fd22d9bc63))
* send the instance's User-Agent to TMDB, IGDB, MyAnimeList, Hardcover and TVmaze ([e2b92e8](https://github.com/MaxRzepkowski/VideTrack/commit/e2b92e8a75ba63a538f6eddecc6ecd045735cbc3))
* show the current library after going back and close title dialogs on navigation ([#180](https://github.com/MaxRzepkowski/VideTrack/issues/180)) ([598e1c4](https://github.com/MaxRzepkowski/VideTrack/commit/598e1c4457268f137eca50a6b15d3fc315667aeb))
* stop imports from duplicating viewings dated by day or by last activity ([#181](https://github.com/MaxRzepkowski/VideTrack/issues/181)) ([9c742ca](https://github.com/MaxRzepkowski/VideTrack/commit/9c742cac8c020dcecd672467fb3d70b9580a1432))
* wait out a busy catalog provider during imports and refreshes ([#184](https://github.com/MaxRzepkowski/VideTrack/issues/184)) ([4b4ad9e](https://github.com/MaxRzepkowski/VideTrack/commit/4b4ad9ea2f3478bfc62296e8b020e2d306bc6baf))


### Dependencies

* bump laravel/framework from 13.44.1 to 13.45.0 in the production group ([#187](https://github.com/MaxRzepkowski/VideTrack/issues/187)) ([bbd3876](https://github.com/MaxRzepkowski/VideTrack/commit/bbd3876821ee4b3f3cc0ee91df74ba5aeb84c14e))
* bump the production group with 3 updates ([#190](https://github.com/MaxRzepkowski/VideTrack/issues/190)) ([423b643](https://github.com/MaxRzepkowski/VideTrack/commit/423b64337f4a65ccdfc9fb97ea080713cd75f5fa))
* bump the vue-and-inertia group with 2 updates ([#188](https://github.com/MaxRzepkowski/VideTrack/issues/188)) ([5c2bc43](https://github.com/MaxRzepkowski/VideTrack/commit/5c2bc4397ae9a4737f3922a5eb20914eec7b8fdc))
* update pki-framework to 1.6.4 for its security fixes ([#191](https://github.com/MaxRzepkowski/VideTrack/issues/191)) ([944386a](https://github.com/MaxRzepkowski/VideTrack/commit/944386a5e0e3c3f11269a6edc998eeb9a2bf267e))
* update the image to FrankenPHP 1.14.1 ([e558349](https://github.com/MaxRzepkowski/VideTrack/commit/e55834994a24c85b801e6111cea041ff433a78eb))
* update web-token/jwt-library to 4.2.10 for JWT advisories ([#176](https://github.com/MaxRzepkowski/VideTrack/issues/176)) ([e8eacd4](https://github.com/MaxRzepkowski/VideTrack/commit/e8eacd40b82ff849c0ef0b112e3ec9a5f97957d6))

## [0.6.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.5.0...v0.6.0) (2026-12-01)


### Features

* add a skip-to-content link and calm motion for readers who ask for less ([f620c9b](https://github.com/MaxRzepkowski/VideTrack/commit/f620c9b01fea8706335f2faeecc56f7766158944))
* back up each account every night and let its owner download the copy ([29ba011](https://github.com/MaxRzepkowski/VideTrack/commit/29ba011355a80eec519e46da07a5fe9b710236c6))
* back up the whole database every night and restore compressed backups ([7d58f50](https://github.com/MaxRzepkowski/VideTrack/commit/7d58f503a01b10ebeab3cc1833630fad5870f8d2))
* compact the SQLite database file in a weekly upkeep ([71a8e71](https://github.com/MaxRzepkowski/VideTrack/commit/71a8e7156a3934c21254d1f8ba833a0e68bc2819))
* count a playback stopped in its credits as watched ([0da5b43](https://github.com/MaxRzepkowski/VideTrack/commit/0da5b43b70826c6d9f35a97679408f15d5cb0e05))
* import what you watch in Nuvio, every quarter hour ([173e585](https://github.com/MaxRzepkowski/VideTrack/commit/173e5857a45eb4a4368b182bd6d65dc407e1939b))
* include profile and settings in the account backup ([06d560f](https://github.com/MaxRzepkowski/VideTrack/commit/06d560fbb60fd7557e24ec6f425c40fb9c19baba))
* log in with the username as well as the e-mail ([fe17e60](https://github.com/MaxRzepkowski/VideTrack/commit/fe17e60e9e7d89c405fcda2c749ad352eaf6364f))
* move connected accounts from Import to Integrations ([1f62a7b](https://github.com/MaxRzepkowski/VideTrack/commit/1f62a7b05ee380240eb1d9bac76fa74b3ed8cada))
* move the expired data clean-up to the Maintenance tab ([e6ccee6](https://github.com/MaxRzepkowski/VideTrack/commit/e6ccee68ce0c00b8cf5fd726eb5c9a9aed71beca))
* open a film or show in Stremio or Nuvio from its page ([ac12fd4](https://github.com/MaxRzepkowski/VideTrack/commit/ac12fd4be4fbe30cfffb26df4cf60252b7ea6f6d))
* remove titles, people and companies nobody holds, every night ([214762a](https://github.com/MaxRzepkowski/VideTrack/commit/214762a54bd8f432033e2fde14e07f5e1c25fed9))
* restore a backup safely with vide:backup:restore ([aac391c](https://github.com/MaxRzepkowski/VideTrack/commit/aac391c3243e354fb7d502aed36f9ce54ebf8651))
* save a settings card with plain buttons under its fields ([8e2b881](https://github.com/MaxRzepkowski/VideTrack/commit/8e2b8814d9db95ce1c91674f36b0b44452a19127))
* say how many entries an import found already in the library ([b837c00](https://github.com/MaxRzepkowski/VideTrack/commit/b837c0014d7f60c5aa46ceccd289ca79e718f6a9))
* show episode descriptions and sort Up Next by least left by default ([9ae1606](https://github.com/MaxRzepkowski/VideTrack/commit/9ae16067a14301c90d07c1ca10983ddc664846d8))
* show since when a scheduled task runs ([d832e3b](https://github.com/MaxRzepkowski/VideTrack/commit/d832e3b025c4c3051651d0a4de34cbd9588adddc))
* show the admin an Instance page that flags a refused provider key ([19901f9](https://github.com/MaxRzepkowski/VideTrack/commit/19901f9fc452b0b9f8dbb706739a78590d35bedb))
* sign release images and attach an SBOM and full provenance ([69a3a14](https://github.com/MaxRzepkowski/VideTrack/commit/69a3a149780dd2515a36ce15e5e8464ed97fdd83))
* warn the admin when background work, storage or Apprise fail ([1e7e271](https://github.com/MaxRzepkowski/VideTrack/commit/1e7e271997aaf00a9e060950ea863cb14090e249))


### Bug Fixes

* back up only before migrating and refuse a newer database ([0c80185](https://github.com/MaxRzepkowski/VideTrack/commit/0c80185b6a58eaee1cc0a5d00ae17364342beaca))
* clear expired cache rows left in the database after the cache moved to files ([83965ac](https://github.com/MaxRzepkowski/VideTrack/commit/83965ac16adce0e3903ab3b1503cdeddfd93e6cf))
* close task runs whose job left the queue and run the task again ([bf3d172](https://github.com/MaxRzepkowski/VideTrack/commit/bf3d172572581131fe76191025b8d73b19b78752))
* connect an account whose key is all a service asks for ([07911a1](https://github.com/MaxRzepkowski/VideTrack/commit/07911a1f8c3bf031bc1c117432b308394e2707be))
* count a Nuvio playback stopped past the completion threshold as watched ([#142](https://github.com/MaxRzepkowski/VideTrack/issues/142)) ([b0b750b](https://github.com/MaxRzepkowski/VideTrack/commit/b0b750be702c35e4d78cb1ae0264092e9cde9b8d))
* keep a single upcoming day on the dashboard at its own width ([#158](https://github.com/MaxRzepkowski/VideTrack/issues/158)) ([24bc434](https://github.com/MaxRzepkowski/VideTrack/commit/24bc434f36ef2b9a4e00fdb454feffa236dfb278))
* let a stopping worker finish its job and resume cut-off work at start ([d25c3ee](https://github.com/MaxRzepkowski/VideTrack/commit/d25c3eef1d00b1032b74bbb7bcdbbbb857b087dd))
* name posters, photo tiles, icons and the bell for screen readers ([7cca863](https://github.com/MaxRzepkowski/VideTrack/commit/7cca8638d2ccca362d654a6696c90e6d85bbd56f))
* never lock an account's owner out over wrong passwords from elsewhere ([d865004](https://github.com/MaxRzepkowski/VideTrack/commit/d865004c4e1453c33cc13bcced1f0547f70a1c82))
* read times without a zone on the user's clock in the API ([#161](https://github.com/MaxRzepkowski/VideTrack/issues/161)) ([c4b95a2](https://github.com/MaxRzepkowski/VideTrack/commit/c4b95a24307aefe18b504fddc6ccd72fee0aba71))
* remove expired file cache entries in the nightly clean-up ([f932f4e](https://github.com/MaxRzepkowski/VideTrack/commit/f932f4e1484604322f08343f9aa3affdcfb6e433))
* report the instance unhealthy when its database cannot be read ([845f456](https://github.com/MaxRzepkowski/VideTrack/commit/845f4567ed44cca3b0b8cf58947a2afe11069f21))
* right-clicking a watched title no longer shows a loader ([#139](https://github.com/MaxRzepkowski/VideTrack/issues/139)) ([66f131f](https://github.com/MaxRzepkowski/VideTrack/commit/66f131f66c5f545453305dba0b5f8fa2479da01a))
* say why a blocked user was signed out ([6f00dee](https://github.com/MaxRzepkowski/VideTrack/commit/6f00deeefa6cb976f6d92f7bcfac1b48536de789))
* ship Debian's latest security fixes in the image ([59f8eb2](https://github.com/MaxRzepkowski/VideTrack/commit/59f8eb2b4a6bfb87e241e7f0d0bdc0dc128cb8e4))
* stop imports logging a viewing another source already logged ([fb95cd8](https://github.com/MaxRzepkowski/VideTrack/commit/fb95cd87b4b9f69763e44b9532fc42947a50f79b))
* stop the false scheduler alarm on start and calm error banners ([#137](https://github.com/MaxRzepkowski/VideTrack/issues/137)) ([1fdc8ad](https://github.com/MaxRzepkowski/VideTrack/commit/1fdc8ad9d02b8a77cd40df4812e4c34288a0cfa7))
* wait out a service that asks for a pause the same way in every import ([3cd7237](https://github.com/MaxRzepkowski/VideTrack/commit/3cd723758cf38d8ebbfa0417e9b8b39f31033351))


### Performance

* refresh the query planner statistics on every start ([#134](https://github.com/MaxRzepkowski/VideTrack/issues/134)) ([cea87b1](https://github.com/MaxRzepkowski/VideTrack/commit/cea87b1155778a15bfff64ce35a54cdc08439c6d))
* shrink the Docker image to half its size ([c1e1a38](https://github.com/MaxRzepkowski/VideTrack/commit/c1e1a387694ceca1460904b90104a3790d0e3e2e))


### Dependencies

* bump @lucide/vue from 1.78.0 to 1.81.0 in the production group ([#152](https://github.com/MaxRzepkowski/VideTrack/issues/152)) ([65d139c](https://github.com/MaxRzepkowski/VideTrack/commit/65d139ced4d065151898aa15b5c1c96328abc518))
* bump @lucide/vue from 1.81.0 to 1.83.0 in the production group ([#163](https://github.com/MaxRzepkowski/VideTrack/issues/163)) ([7d1f416](https://github.com/MaxRzepkowski/VideTrack/commit/7d1f4165e270511aee17cc1a8a0693e50b05088b))
* update the image to PHP 8.5.13 and FrankenPHP 1.14 ([9b1eb65](https://github.com/MaxRzepkowski/VideTrack/commit/9b1eb65e2458657e36bc34c0f8a9854881a6598f))

## [0.5.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.4.0...v0.5.0) (2026-11-26)


### ⚠ BREAKING CHANGES

* name a statistics tile's total `amount`, not `minutes`, in the API ([#130](https://github.com/MaxRzepkowski/VideTrack/issues/130))

### Features

* add up to 25 titles to a list in one API call ([b88f8ed](https://github.com/MaxRzepkowski/VideTrack/commit/b88f8ed50165614d4e3e73a50b1a539469f8f288))
* let the assistant add many titles to a list at once ([2fab00a](https://github.com/MaxRzepkowski/VideTrack/commit/2fab00a9f3b779ffd1b622e13a486fc979c7f49e))
* let the assistant reorder and duplicate lists ([484a4b7](https://github.com/MaxRzepkowski/VideTrack/commit/484a4b779a0566c26f2422286ece542182a401a4))
* show how many notifications are unread on the bell ([#131](https://github.com/MaxRzepkowski/VideTrack/issues/131)) ([e3b5bee](https://github.com/MaxRzepkowski/VideTrack/commit/e3b5beeb8cf75e1c21403d6bde70937301f7cfdd))


### Bug Fixes

* count release and added days on Suggestions in the viewer's time zone ([#119](https://github.com/MaxRzepkowski/VideTrack/issues/119)) ([a7b53b7](https://github.com/MaxRzepkowski/VideTrack/commit/a7b53b733c08d6f3938bf19cc1094873cc91e541))
* keep outside times and statistics on APP_TIMEZONE instead of UTC ([#122](https://github.com/MaxRzepkowski/VideTrack/issues/122)) ([4b7a90d](https://github.com/MaxRzepkowski/VideTrack/commit/4b7a90d52be5fc18751144f010c08fd20ab9eb02))
* keep refreshing collections when one comes from a disabled provider ([#117](https://github.com/MaxRzepkowski/VideTrack/issues/117)) ([b966646](https://github.com/MaxRzepkowski/VideTrack/commit/b966646709d425e4b1e832d2daefc1ca245cde1c))
* let your own bell, then the backlog, decide where a title shows over its status ([#118](https://github.com/MaxRzepkowski/VideTrack/issues/118)) ([3957f41](https://github.com/MaxRzepkowski/VideTrack/commit/3957f41fb4b52ce58cda47fe3b4a2a6fd520d8dc))
* mark a season's first episode as its premiere when numbering is absolute ([#124](https://github.com/MaxRzepkowski/VideTrack/issues/124)) ([4d3ddd9](https://github.com/MaxRzepkowski/VideTrack/commit/4d3ddd9117b0fb3eca652cb1e442b00badce0208))
* name a statistics tile's total `amount`, not `minutes`, in the API ([#130](https://github.com/MaxRzepkowski/VideTrack/issues/130)) ([74eee6e](https://github.com/MaxRzepkowski/VideTrack/commit/74eee6e2c8d38cd025f2e75475853cce2e3dd1f7))
* name an RSS feed's language in a form feed readers understand ([#129](https://github.com/MaxRzepkowski/VideTrack/issues/129)) ([d08ca73](https://github.com/MaxRzepkowski/VideTrack/commit/d08ca739dac9109983a03e8dd2243680d25739c6))
* stop the assistant's answers repeating a title's state ([#128](https://github.com/MaxRzepkowski/VideTrack/issues/128)) ([f06b337](https://github.com/MaxRzepkowski/VideTrack/commit/f06b3373f7fc3abf5858e0956681244bddc535b9))
* write durations and range filters the way each language does ([#120](https://github.com/MaxRzepkowski/VideTrack/issues/120)) ([bb1ca5b](https://github.com/MaxRzepkowski/VideTrack/commit/bb1ca5bdf9ab8d2d822ba599ae10aa72e3391a2e))


### Performance

* load the modals and the command palette only when first opened ([a057dd5](https://github.com/MaxRzepkowski/VideTrack/commit/a057dd5f7b71a88cd7984752ca284a0b86d5052a))
* open a game company's page in one request to IGDB instead of three ([105e1ea](https://github.com/MaxRzepkowski/VideTrack/commit/105e1ea24a9ee6f120a43bb4f0f6e5c58dfe099d))
* open the calendar, countdowns and home page about twice as fast ([d64fc49](https://github.com/MaxRzepkowski/VideTrack/commit/d64fc493f588ee5f42c3dbc0cafc19332c2b609e))
* open the history, ratings and favorites panels faster ([3637d43](https://github.com/MaxRzepkowski/VideTrack/commit/3637d4398236f79914963ef13d620358c64d6049))
* send the bell's list only once the bell is opened ([d501eef](https://github.com/MaxRzepkowski/VideTrack/commit/d501eef945f134b83fde1a22a7baf848b1e31ba1))
* trim about 30 KB from every page's first load ([b7d72ea](https://github.com/MaxRzepkowski/VideTrack/commit/b7d72eaefccd6603853c7a5038024569a16b8092))


### Dependencies

* bump the production group with 3 updates ([#125](https://github.com/MaxRzepkowski/VideTrack/issues/125)) ([374d70e](https://github.com/MaxRzepkowski/VideTrack/commit/374d70edebfa91b4b48332d32242459bb61478b1))
* bump the production group with 3 updates ([#127](https://github.com/MaxRzepkowski/VideTrack/issues/127)) ([3f8e55d](https://github.com/MaxRzepkowski/VideTrack/commit/3f8e55da5e8654eda4c114771617153db8050f0b))
* bump vue from 3.5.45 to 3.5.46 in the vue-and-inertia group ([#126](https://github.com/MaxRzepkowski/VideTrack/issues/126)) ([c430f73](https://github.com/MaxRzepkowski/VideTrack/commit/c430f736f78aae6ca10e157fa770065ad483cf65))
* update Symfony to 8.1.12 for mailer, routing and http-kernel advisories ([#121](https://github.com/MaxRzepkowski/VideTrack/issues/121)) ([0b0caec](https://github.com/MaxRzepkowski/VideTrack/commit/0b0caecf4dfa5a4f84da9562b3184501beebeb9e))

## [0.4.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.3.0...v0.4.0) (2026-11-24)


### Features

* add Brazilian Portuguese as an interface language ([#100](https://github.com/MaxRzepkowski/VideTrack/issues/100)) ([7d12528](https://github.com/MaxRzepkowski/VideTrack/commit/7d125282490aad5cb8ad6b4583ea349a195663bb))
* add Czech as an interface language ([#104](https://github.com/MaxRzepkowski/VideTrack/issues/104)) ([96e0481](https://github.com/MaxRzepkowski/VideTrack/commit/96e04816fe7bac3d2d397d4bfa2450b22112d29d))
* add Dutch as an interface language ([#102](https://github.com/MaxRzepkowski/VideTrack/issues/102)) ([0990582](https://github.com/MaxRzepkowski/VideTrack/commit/0990582ee29925b9d29f0bf8d3cf101ca1d87572))
* add French as an interface language ([#98](https://github.com/MaxRzepkowski/VideTrack/issues/98)) ([2048b36](https://github.com/MaxRzepkowski/VideTrack/commit/2048b369bf357e5397cc045530e2fdc083f69aa6))
* add German as an interface language ([#97](https://github.com/MaxRzepkowski/VideTrack/issues/97)) ([8f2bbe6](https://github.com/MaxRzepkowski/VideTrack/commit/8f2bbe6fa82d957128520265e863ae4ea1f773eb))
* add Italian as an interface language ([#101](https://github.com/MaxRzepkowski/VideTrack/issues/101)) ([21161e4](https://github.com/MaxRzepkowski/VideTrack/commit/21161e4dc44a089b9c9831f8d4301d458d81a106))
* add Japanese as an interface language ([#108](https://github.com/MaxRzepkowski/VideTrack/issues/108)) ([42f6706](https://github.com/MaxRzepkowski/VideTrack/commit/42f6706c6acbbc35751678e3d6969fe8a1ae5c25))
* add Korean as an interface language ([#109](https://github.com/MaxRzepkowski/VideTrack/issues/109)) ([1bd2e8a](https://github.com/MaxRzepkowski/VideTrack/commit/1bd2e8a8da4eff70b84906c79a68cb33f4152fe5))
* add Russian as an interface language ([#106](https://github.com/MaxRzepkowski/VideTrack/issues/106)) ([d0c5836](https://github.com/MaxRzepkowski/VideTrack/commit/d0c5836a15d4cfb7b8366d2cc9db60bdf3031d82))
* add Simplified Chinese as an interface language ([#107](https://github.com/MaxRzepkowski/VideTrack/issues/107)) ([17ae29c](https://github.com/MaxRzepkowski/VideTrack/commit/17ae29c85b2e448e5e834fac6d4a1792b040d8d9))
* add Spanish as an interface language ([#99](https://github.com/MaxRzepkowski/VideTrack/issues/99)) ([acf68f5](https://github.com/MaxRzepkowski/VideTrack/commit/acf68f5d725f0a108187516b165e6ef31b44da50))
* add Swedish as an interface language ([#105](https://github.com/MaxRzepkowski/VideTrack/issues/105)) ([7c98cf9](https://github.com/MaxRzepkowski/VideTrack/commit/7c98cf9df25dde7a8908af2876e57803e4c11d67))
* add Ukrainian as an interface language ([#103](https://github.com/MaxRzepkowski/VideTrack/issues/103)) ([bfd2476](https://github.com/MaxRzepkowski/VideTrack/commit/bfd2476936f163f97593a3f66bf8253eb5523278))


### Bug Fixes

* ask for the password before the account's e-mail changes ([#114](https://github.com/MaxRzepkowski/VideTrack/issues/114)) ([44036bb](https://github.com/MaxRzepkowski/VideTrack/commit/44036bb58755d7ea43c0f704f746c98b08b80a65))
* keep a private profile's lists and a blocked account's feeds closed ([#112](https://github.com/MaxRzepkowski/VideTrack/issues/112)) ([e873fe6](https://github.com/MaxRzepkowski/VideTrack/commit/e873fe6097ddacc014da44439b628de73869d281))
* labels that meant two things get their own words ([#95](https://github.com/MaxRzepkowski/VideTrack/issues/95)) ([7ae0d68](https://github.com/MaxRzepkowski/VideTrack/commit/7ae0d68714070989f2175ad0e4aa851cace920a6))
* never make an existing account an administrator on start ([#113](https://github.com/MaxRzepkowski/VideTrack/issues/113)) ([fc352aa](https://github.com/MaxRzepkowski/VideTrack/commit/fc352aaac545f1e6328b9adbd92ccab5b6bdf065))
* open the home network to every account, the server only to admins ([#111](https://github.com/MaxRzepkowski/VideTrack/issues/111)) ([da67ff4](https://github.com/MaxRzepkowski/VideTrack/commit/da67ff4a66d1e3e5f2ca846baee16160ceac4376))
* switch off Caddy's admin API in the image ([#110](https://github.com/MaxRzepkowski/VideTrack/issues/110)) ([a0a8e41](https://github.com/MaxRzepkowski/VideTrack/commit/a0a8e4174b90fd8ecd9c6af23a05e09f47d5ab93))


### Dependencies

* bump dedoc/scramble from 0.13.54 to 0.13.55 in the production group ([#91](https://github.com/MaxRzepkowski/VideTrack/issues/91)) ([579d357](https://github.com/MaxRzepkowski/VideTrack/commit/579d35759c01d9e2dd541cbfb25ffdf790f3e01b))
* bump the production group with 2 updates ([#94](https://github.com/MaxRzepkowski/VideTrack/issues/94)) ([21d9cda](https://github.com/MaxRzepkowski/VideTrack/commit/21d9cda3369c7236dac98e09b49876c1b17a2107))

## [0.3.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.2.0...v0.3.0) (2026-11-22)


### Features

* a click on a menu group opens its first page, library reordered ([dd25a67](https://github.com/MaxRzepkowski/VideTrack/commit/dd25a6762590fa431a25a6b2dc6024233c4593f7))
* a finished title's button says when it was finished ([31a91a9](https://github.com/MaxRzepkowski/VideTrack/commit/31a91a96c3d8b882f76ca2b101162a198280b622))
* a title cut short shows in full on hover ([936f85b](https://github.com/MaxRzepkowski/VideTrack/commit/936f85b60fe2c5f09d469255cd95408003cac11c))
* card menu on phones says the rating, lists and heart a title holds ([1a16a43](https://github.com/MaxRzepkowski/VideTrack/commit/1a16a43ce34530763bc16c515a98cef318c092a9))
* choose how much adult content search and browsing show ([f9c327d](https://github.com/MaxRzepkowski/VideTrack/commit/f9c327dd8d8e22162061fd704620993982160e0c))
* choose imports and exports from tiles with service logos ([14de870](https://github.com/MaxRzepkowski/VideTrack/commit/14de87026f130ec8fb89635e115eeaea6c118f70))
* compare ratings and hide what you know on other people's panels ([e747c46](https://github.com/MaxRzepkowski/VideTrack/commit/e747c4676e55b3fed76a16a97d7bb5cad1e515b4))
* details open in the shared dialog with refresh as one of its rows ([12a0ce0](https://github.com/MaxRzepkowski/VideTrack/commit/12a0ce03d645d68c7be641d65cc996bcb4078c5b))
* following gets its own page under releases instead of a profile tab ([fa9abd7](https://github.com/MaxRzepkowski/VideTrack/commit/fa9abd7f00c1764f85cfab04b29b7fdd3630cc42))
* group the main menu into library, discover and releases ([a4fd22b](https://github.com/MaxRzepkowski/VideTrack/commit/a4fd22b5fa7dbe6cbe70aca9189b8916e22e0b33))
* import a Hardcover library through a connected account ([24ca400](https://github.com/MaxRzepkowski/VideTrack/commit/24ca4002552663c4d8134a9d7cd8df324d27b953))
* import audiobooks and e-books from an Audiobookshelf server ([143a24e](https://github.com/MaxRzepkowski/VideTrack/commit/143a24eba8e559f7a81a91fb75b5b690b788378b))
* import beaten and played games from RetroAchievements ([87fe7eb](https://github.com/MaxRzepkowski/VideTrack/commit/87fe7eb4efa83f0a463861c676f22d49b42f3aa8))
* import books from a BookWyrm export ([0878276](https://github.com/MaxRzepkowski/VideTrack/commit/08782762dcbb3bd6d36cde2043bd06c6ad0c736f))
* import books read and being read from a Storyteller server ([1b3e112](https://github.com/MaxRzepkowski/VideTrack/commit/1b3e1125da06b36cf359ea83d57f8e23099a6eb2))
* import history, ratings and lists from a WeTrakr export ([bd0c27f](https://github.com/MaxRzepkowski/VideTrack/commit/bd0c27f2d7bc889b2ebd2161937c2d9df221608c))
* import history, ratings, watchlist and lists from an MDBList account ([29dbfea](https://github.com/MaxRzepkowski/VideTrack/commit/29dbfea03908425c038c52d224fc3626e0f2960f))
* import manga reading and lists from a MangaBaka account ([f4ed8be](https://github.com/MaxRzepkowski/VideTrack/commit/f4ed8bec84449d3484a4760c5ff159074ab24360))
* import manga, comics and books read and being read from a Kavita server ([4c985e0](https://github.com/MaxRzepkowski/VideTrack/commit/4c985e0575cf4f0af3d10d03875e9110bb67c3df))
* import reading from KOReader's statistics ([76f1850](https://github.com/MaxRzepkowski/VideTrack/commit/76f18506386c33c0062c04f15f0fc2b68b762e82))
* import watchlist, favorites, ratings and lists from a TMDB account ([291457b](https://github.com/MaxRzepkowski/VideTrack/commit/291457b3f5890e1d03998175bcb22d89d6eb0e53))
* install VideTrack as an app on phones and computers ([1af944e](https://github.com/MaxRzepkowski/VideTrack/commit/1af944ebe8c6a16a9891febb5f07c1738a528083))
* let AI assistants use your library through an MCP server ([90507b4](https://github.com/MaxRzepkowski/VideTrack/commit/90507b4b4ef3a77d0c6f7c7eb632c96b74617c93))
* list your countdowns in the API and for AI assistants ([3fd4704](https://github.com/MaxRzepkowski/VideTrack/commit/3fd4704630bd71cd9db96613a77aa56b1e0a3149))
* long descriptions on title pages fold behind "Show more" ([12c447a](https://github.com/MaxRzepkowski/VideTrack/commit/12c447a68108a82e3c4e1cb68c91021de2807527))
* make the settings wider and consistent, with a steady save bar ([c0d5b27](https://github.com/MaxRzepkowski/VideTrack/commit/c0d5b275e17aca169d947b26ebd72109d0756eb6))
* move the calendar subscription to its own settings page ([42d9387](https://github.com/MaxRzepkowski/VideTrack/commit/42d93879c40489b5cc39a01297fd6f5c05466395))
* one action per state in the status dialog, with steps and a way back ([732b483](https://github.com/MaxRzepkowski/VideTrack/commit/732b4835ca8785eb527b6927b3ca0e555cd8930e))
* page headings wear the colour of their menu group ([e7bb4b4](https://github.com/MaxRzepkowski/VideTrack/commit/e7bb4b469d556e79c6792902e79109e4ec63e761))
* pick what to search with a button per kind on the new search page ([05c41df](https://github.com/MaxRzepkowski/VideTrack/commit/05c41dffb8cb6ea435035d67a48757552c2b38a4))
* rate with ten stars and confirm in the new dialog, a sheet on phones ([58fa9a8](https://github.com/MaxRzepkowski/VideTrack/commit/58fa9a86c5a0002dc0e9bd4e0a93eaae29742713))
* read your statistics in the API and through AI assistants ([b095073](https://github.com/MaxRzepkowski/VideTrack/commit/b095073253864f7af12c0e693f9acbe59a022fce))
* remember where each history entry came from ([c8ae25c](https://github.com/MaxRzepkowski/VideTrack/commit/c8ae25c03c6e0ef626361e94f7349ef24dc1e852))
* see what is trending in the API and through AI assistants ([3556beb](https://github.com/MaxRzepkowski/VideTrack/commit/3556beb27a9c31142dcc22550f29fea88c2539ba))
* set tracking sources and options per media type ([6403bb6](https://github.com/MaxRzepkowski/VideTrack/commit/6403bb62af41f55b33ffe50f91d4f9e56a199ce1))
* show DLC, remakes and remasters beside the games you track ([3b728aa](https://github.com/MaxRzepkowski/VideTrack/commit/3b728aa44a2ff976a39f3b0300402c96dbe190f3))
* show notifications in the browser and the installed app ([1a83c39](https://github.com/MaxRzepkowski/VideTrack/commit/1a83c395540d94fca50808e510754847d78b3550))
* show what a title is based on and what it became in other media ([88f39ee](https://github.com/MaxRzepkowski/VideTrack/commit/88f39eeb2d732433ea1c0c7ced98167c75dfe314))
* show what each notification changed, by day, in a redesigned bell ([a3b08c5](https://github.com/MaxRzepkowski/VideTrack/commit/a3b08c58d7511a40ef952bbc77c82cb31bd34c49))
* sort the history by how many times each title was finished ([3c9b2e8](https://github.com/MaxRzepkowski/VideTrack/commit/3c9b2e88447c1f39623e4e93f5a65fe3ee7a01f7))
* the command palette finds your lists and collections ([720250c](https://github.com/MaxRzepkowski/VideTrack/commit/720250cd6d5c2834d7464f6b3cf517cf9ff2af82))
* the rating dialog says the score under the mouse ([82a5172](https://github.com/MaxRzepkowski/VideTrack/commit/82a5172ba41517158887ac01f08906755d8d40e8))
* tick lists in the new dialog, each saying how many items it holds ([0345ec9](https://github.com/MaxRzepkowski/VideTrack/commit/0345ec9767b96923f6304f036d99e61eab00a56c))


### Bug Fixes

* a calendar card of several episodes lights up on hover like the rest ([0006c4c](https://github.com/MaxRzepkowski/VideTrack/commit/0006c4cff42f893935c67fcce57d3a73b63a0daa))
* a collection offers its refresh once, in its details window ([787e8e1](https://github.com/MaxRzepkowski/VideTrack/commit/787e8e1a0b126f4443d05afa8f5aefb89ed86b59))
* a title tied to an ancient book no longer fails to open ([53802b9](https://github.com/MaxRzepkowski/VideTrack/commit/53802b9c6bbc6f090c4a54e2bbb7b6c3564a70e2))
* choose a rating with a finger and save it, instead of rating on the first tap ([d4c0417](https://github.com/MaxRzepkowski/VideTrack/commit/d4c04178bd59e84c955f393807eb0084d907f205))
* connect Hardcover with your own API key, nothing to set up in .env ([3af184b](https://github.com/MaxRzepkowski/VideTrack/commit/3af184bbf8094b54c93f7292890442b0327ea552))
* connect MangaBaka with a personal token, nothing to set up in .env ([ff38a9b](https://github.com/MaxRzepkowski/VideTrack/commit/ff38a9b8c49ac008fd84ff068c0babc2d7c7b07a))
* connect MDBList with your own API key, nothing to set up in .env ([8543ab2](https://github.com/MaxRzepkowski/VideTrack/commit/8543ab29d4d8e0658e0a980cf6018289e4473d59))
* connect Simkl through your own Simkl app, nothing to set up in .env ([c374356](https://github.com/MaxRzepkowski/VideTrack/commit/c374356cfb652d1907f6c526f1808d9de50e37b5))
* deleting a list goes to your lists instead of a missing page ([e7140a3](https://github.com/MaxRzepkowski/VideTrack/commit/e7140a3d302a87f1e2986e4524b3e08959220470))
* drop connections made through an operator's app instead of expiring them ([56b63ba](https://github.com/MaxRzepkowski/VideTrack/commit/56b63ba3f5bb1154ec592a19b294baba232c37e5))
* import Steam with your own Web API key, nothing to set up in .env ([3e277d4](https://github.com/MaxRzepkowski/VideTrack/commit/3e277d4f50aa2d0709ecd7d72ba8514a2a0d9de6))
* keep a Simkl connection when a token refresh is only rate-limited ([c22f351](https://github.com/MaxRzepkowski/VideTrack/commit/c22f35191b5e87c0c62b86214a98648691362674))
* keep the bell's unread count and list on the notifications page ([e8514ca](https://github.com/MaxRzepkowski/VideTrack/commit/e8514cafb675bc4725f3d6db3236b30f36329c62))
* menu rows of Library and Releases fill with their colour on hover ([d1a5c51](https://github.com/MaxRzepkowski/VideTrack/commit/d1a5c5171b7e0b08f21d6adc18b012c31d2ccd04))
* open uploaded databases read-only without leaving files beside them ([44678c9](https://github.com/MaxRzepkowski/VideTrack/commit/44678c93bbd565e60b4f229d683be29eb6c0cf53))
* pages show their texts from the first paint, never their keys ([498f03d](https://github.com/MaxRzepkowski/VideTrack/commit/498f03d17c09156783cc7f79881c36aa58f1fbf6))
* pull the bell's sheet down to close, and delete a notification from its row ([1ce1b9e](https://github.com/MaxRzepkowski/VideTrack/commit/1ce1b9ead308444839659482ecd48f0fcc16c8f7))
* recommended and similar titles no longer share one name ([d21e5d4](https://github.com/MaxRzepkowski/VideTrack/commit/d21e5d44191f88aec3e4872906d2f632c3287e9b))
* stop going over a service's request limit at the turn of a minute ([5b82d70](https://github.com/MaxRzepkowski/VideTrack/commit/5b82d708133889d9e27e9b65e7c4d8258f23249d))


### Performance

* profile panels open several times faster ([cd95aca](https://github.com/MaxRzepkowski/VideTrack/commit/cd95acaa657c97ff0b692e7479048ecce2e295d6))
* warm trending shelves only in languages somebody reads in ([3bad9be](https://github.com/MaxRzepkowski/VideTrack/commit/3bad9beb50e6ef2f50c6fae99a463c28a04e1339))


### Dependencies

* bump simple-icons from 16.37.0 to 16.38.0 in the production group ([#65](https://github.com/MaxRzepkowski/VideTrack/issues/65)) ([2348b03](https://github.com/MaxRzepkowski/VideTrack/commit/2348b03de82d55b7c5e293de42a086f785efd002))
* bump the production group with 5 updates ([#64](https://github.com/MaxRzepkowski/VideTrack/issues/64)) ([c83e493](https://github.com/MaxRzepkowski/VideTrack/commit/c83e4934a552309aa6fcf0038952cd878d3684b0))

## [0.2.0](https://github.com/MaxRzepkowski/VideTrack/compare/v0.1.0...v0.2.0) (2026-11-18)


### ⚠ BREAKING CHANGES

* stop sending the visitor's browser header to providers ([#49](https://github.com/MaxRzepkowski/VideTrack/issues/49))

### Features

* add webhooks to settings ([5cdbff5](https://github.com/MaxRzepkowski/VideTrack/commit/5cdbff5f238c03e17bcbb9445c6f02b8783a1787))
* browse manga by MyAnimeList's rankings on the discover page ([2c658c0](https://github.com/MaxRzepkowski/VideTrack/commit/2c658c0511ec62efc4ad822857f26ef540ca4002))
* compare your ratings with everyone else's in statistics ([f914194](https://github.com/MaxRzepkowski/VideTrack/commit/f91419467654ac4445d5092188c84db5920a6dea))
* export anime and manga lists in MyAnimeList's XML format ([58af4c2](https://github.com/MaxRzepkowski/VideTrack/commit/58af4c20325f4b15628ab52dd4f2ffb02d7bb6ba))
* fill out the manga page with MyAnimeList's details ([fd93879](https://github.com/MaxRzepkowski/VideTrack/commit/fd93879876e00347b586a0fb98b55192531d64ed))
* fit statistics to phone screens and screen readers ([2332b82](https://github.com/MaxRzepkowski/VideTrack/commit/2332b8214075ccb77a8dfbd35f332af7272f981b))
* import a MyAnimeList XML export file ([209c5c5](https://github.com/MaxRzepkowski/VideTrack/commit/209c5c56b46d47d619a88177cad357eee81f077f))
* import from Letterboxd, TV Time, StoryGraph, Backloggd and Jellyfin Playback Reporting ([cde2e49](https://github.com/MaxRzepkowski/VideTrack/commit/cde2e4957874b778f233ef4877ae66bb3fa89dfb))
* import from Netflix, Playnite, GOG Galaxy, Calibre and five more ([055c415](https://github.com/MaxRzepkowski/VideTrack/commit/055c4151284c78e99f27ef157a4335fce031e327))
* link statistics from the dashboard and your profile ([d7afb4d](https://github.com/MaxRzepkowski/VideTrack/commit/d7afb4ded5d58479b3993956c441c9c11489db60))
* log in with your own OpenID Connect server, Google, GitHub or GitLab ([f374558](https://github.com/MaxRzepkowski/VideTrack/commit/f37455830c3d601e9ee03f02f919b76854824bf0))
* narrow the calendar feed, follow it as RSS and replace its address ([4337d09](https://github.com/MaxRzepkowski/VideTrack/commit/4337d09de10fe6060cddfd405d32a1bb27fd66d6))
* notification channels for Discord, e-mail and Apprise services ([200f78f](https://github.com/MaxRzepkowski/VideTrack/commit/200f78f9f96a7190b21dcfeec34fb38320b3a083))
* one notification per new title and per show's episodes on a day ([6b83cba](https://github.com/MaxRzepkowski/VideTrack/commit/6b83cba19b657a201b2a00e7d92a1c3af2f1cdde))
* pick the statistics period and type from a sticky toolbar ([e8286bf](https://github.com/MaxRzepkowski/VideTrack/commit/e8286bf07fff78d3fd7d51e00084e7be39462990))
* send library changes and notifications to your webhooks ([6b17ba6](https://github.com/MaxRzepkowski/VideTrack/commit/6b17ba68b5132b24a764f7bddcc9baa1700f0a66))
* show a manga's sequels and spin-offs from MyAnimeList ([cc8e17e](https://github.com/MaxRzepkowski/VideTrack/commit/cc8e17e8aedbcc88ef56a79ec76b417264df3d02))
* show manga rankings as tiles and recommendations higher up ([82a0a17](https://github.com/MaxRzepkowski/VideTrack/commit/82a0a176284a8b569a8aabd5b34342957abe697f))
* show the cast, directors, writers and authors behind your titles ([bf65e99](https://github.com/MaxRzepkowski/VideTrack/commit/bf65e9908e585d8716c6cf982afaed35cbf45ece))
* show title origins and their networks or studios in statistics ([2d26ac9](https://github.com/MaxRzepkowski/VideTrack/commit/2d26ac9180b6d3dbeff09fc48efa5651604ed2ca))
* show your longest streak, busiest day and biggest marathon ([94512f2](https://github.com/MaxRzepkowski/VideTrack/commit/94512f2380171ce6d04ac140f36a9cd41c2a115c))
* statistics page with time spent, activity, genres and reading time ([f0d1ee0](https://github.com/MaxRzepkowski/VideTrack/commit/f0d1ee0c35b18eecf6669b69a0d2c1e3a0d6887a))


### Bug Fixes

* call a season premiere the episode TMDB marks as opening it ([0e86780](https://github.com/MaxRzepkowski/VideTrack/commit/0e867804d4f5c81f9ed3de1ebb5b748f40ef9947))
* hide only adult manga, not suggestive ones, from search ([dbbf471](https://github.com/MaxRzepkowski/VideTrack/commit/dbbf47173cd02aae388aec6a80a392a555eb59bd))
* keep a separator from starting a wrapped line of facts ([b4077ee](https://github.com/MaxRzepkowski/VideTrack/commit/b4077ee833d3184780f046504f1096541f9ed692))
* show a manga start known only to the year as the year ([8d1aa61](https://github.com/MaxRzepkowski/VideTrack/commit/8d1aa61620ce779b7973a8621b5942fb1d921c00))
* show manga under their English title ([#46](https://github.com/MaxRzepkowski/VideTrack/issues/46)) ([e48c356](https://github.com/MaxRzepkowski/VideTrack/commit/e48c356ecd3d9a435953b3c963c8da6090f324ba))
* show the header menu in a drawer on tablets ([d8b079c](https://github.com/MaxRzepkowski/VideTrack/commit/d8b079c76d19778deb1bf9f310ce31be292289ef))
* show the running version and a source link in the footer ([#51](https://github.com/MaxRzepkowski/VideTrack/issues/51)) ([2a15919](https://github.com/MaxRzepkowski/VideTrack/commit/2a15919cd26760e0cbb0ff93d6f927f24939a703))
* stop sending the visitor's browser header to providers ([#49](https://github.com/MaxRzepkowski/VideTrack/issues/49)) ([fac48c5](https://github.com/MaxRzepkowski/VideTrack/commit/fac48c51644404fb4a59f3dbe4ade2f07abc36ca))


### Performance

* keep worked-out statistics until your library changes ([0c8c9c3](https://github.com/MaxRzepkowski/VideTrack/commit/0c8c9c39346d8e705dde0ddfbffa815afb4b6ef5))

## 0.1.0 (2026-11-15)

The first public release of VideTrack, a self-hosted tracker for movies, TV shows, games, books, manga and comics.

### What it does

- Keeps movies, shows, games, books, manga and comics in one library, with the next episode of every show you watch and whatever you are in the middle of.
- Follows upcoming releases in a calendar and countdowns, which you can also subscribe to from your own calendar app.
- Tells you about new releases of the titles, people and studios you follow, in the app or on Discord.
- Ratings, favorites, a backlog and your own lists, with a full history including rewatches.
- Suggestions based on what you finished, on a page of their own.
- Imports from Trakt, Simkl, IMDb, Goodreads, MyAnimeList, AniList, Kitsu, Steam and more; logs what you watch from Plex, Jellyfin, Emby or Tautulli; exports a full backup, CSV, or files for IMDb and Letterboxd.
- An account for everyone at home, in English or Polish, and an API for your own scripts.

### Install

One Docker container with one SQLite file: follow [Install](https://github.com/MaxRzepkowski/VideTrack#install) in the README. Images for amd64 and arm64: `ghcr.io/maxrzepkowski/videtrack:0.1.0` (also `0.1` and `latest`).
