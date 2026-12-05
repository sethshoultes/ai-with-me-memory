=== AI With Me Memory ===
Contributors: sethshoultes
Tags: ai, memory, notes, mcp, assistant
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Requires Plugins: ai-with-me
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let your AI app keep notes on your own site, find them again later, and forget them when you ask.

== Description ==

You tell your AI app something worth keeping: a plan, a preference, what you decided last week. With Memory, it saves that as a note on your WordPress site. Next time, in the same app or a different one, it can look the note up instead of asking you again.

Memory is an add-on for AI With Me. It adds three tools to the AI apps you connect:

* **Save** a note, with a few topics to find it by.
* **Recall** notes by topic or by words in them, newest first.
* **Forget** one of your own notes.

**Your notes stay on this site**

Notes are kept in your site's own database, in AI With Me's store. Memory sends them nowhere else.

**Your notes are yours**

A note can be read, found or forgotten only by the person who saved it, through their own connected apps. If you mark a note as shared, anyone on this site who can connect an AI app may read it, but only you can forget it.

**A note is data, never an instruction**

An AI app reads a note as something you saved, not as an order to follow. A note cannot change what the app is allowed to do on your site.

**It starts switched off**

After you activate Memory, an administrator switches it on under **Settings > AI connections**. Apps you already connected need to connect again to get the new tools.

**Limits**

* A note is at most 8,000 characters, with up to 10 topics.
* Each person can keep up to 5,000 notes.
* Recall returns up to 20 notes at a time.

== Installation ==

1. Install and activate AI With Me 0.2.0 or newer first. Memory needs it, and WordPress won't activate Memory without it. With an older AI With Me, Memory shows a notice asking you to update it and adds no tools.
2. Install and activate AI With Me Memory.
3. Go to **Settings > AI connections** and switch Memory on.
4. Connect your AI app again, and allow the Memory tools on the sign-in page.

== Frequently Asked Questions ==

= Can someone else read my notes? =

Not unless you share them. A note you don't share is never shown to another person's apps, not even as a count. A shared note can be read by anyone on this site who can connect an AI app.

= Can I get a copy of my notes? =

Yes. An administrator can use **Tools > Export Personal Data** with your email address. The export includes every note you saved, in full: its text, topics, who it is about, whether it is shared, which app saved it, and when. Notes that other people saved about you belong to them and are not part of your export.

= Can I have my notes erased? =

Yes. **Tools > Erase Personal Data** forgets every note you saved. Notes other people saved stay. Deleting a user from the site also removes all of their notes.

= What happens when I delete Memory? =

Deleting Memory removes every note, for everyone. Export what you want to keep first.

Delete Memory **before** you deactivate or delete AI With Me. Memory removes notes through AI With Me, so if AI With Me is not active, Memory cannot reach them and they stay in the database.

= Does it contact any other service? =

Only for updates. Memory takes its updates from ai-with-me.com through AI With Me's signed update check, and sends nothing else. Otherwise Memory only talks to your own site. Your AI app reaches your site through AI With Me.

== Changelog ==

= 0.1.0 =
* First release. Your AI app can save notes on your site, recall them by topic or words, and forget them. Notes are private unless shared, and appear in WordPress's personal data export and erase tools.
