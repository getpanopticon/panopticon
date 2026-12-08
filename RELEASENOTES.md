> [!IMPORTANT]
> **This is a security release. Please update as soon as possible.**

> [!NOTE]
> After upgrading, each site's Scheduled Update Summary email may be sent once more, even if its updates have not changed. The summary now includes the security level of extension updates, so Panopticon considers it different from the one it last sent. This happens only once.

## Highlights

**Security fixes.** Earlier versions let users who can log into your Panopticon do things they should not be able to. The most serious issues are:

* Any logged-in user could change another user’s password, email, and name, including a Superuser’s.
* Extension installation accepted any file. On some web servers an uploaded PHP file could then be run.
* Site administrators could read and delete any file on the server through the JSON API.

This version also fixes several ways to reach or change sites and scheduled tasks without permission, and updates PHPMailer and the library used for Web Push notifications, both of which had security fixes of their own.

**New permissions.** The old privileges are replaced by Superusers, Self-serve users, and user groups with a Viewer or Manager role. Your users and groups are converted when you upgrade. Some people may end up with different access than before: Superusers get a notice on the Dashboard listing who, so please review it. See [Permissions in Panopticon 2.6.0](https://github.com/getpanopticon/panopticon/wiki/Permissions-in-Panopticon-2.6.0). [gh-1131]

**If you have ever deleted a user group,** check the groups of each of your users. The user edit page may have saved the wrong ones, giving them access they should not have. [gh-1130]

**If you have custom code in `user_code`, plugins, or command line scripts,** check them after upgrading:

* The old permission names (`panopticon.view`, `.run`, `.admin`, `.addown`, `.editown`) no longer grant anything, and `group:add` takes `--role` instead of `--privilege`.
* Guzzle 8 and PHPMailer 7 may require changes to code which makes HTTP requests, or extends the mailer.
* HTTPS connections made by Panopticon, e.g. to your sites, now require TLS 1.2 or later. This applies even if you have no custom code.

**Security levels of Joomla! extension updates.** Joomla! 5.4.9 and later, and Joomla! 6.2 and later, let developers mark an extension update as a security release, with a level of Low, Medium, High, or Critical. Panopticon now shows that level wherever it lists extension updates, and turns the Sites Overview updates badge red when any of them is a security release. It sends a dedicated “Security Update Found” email and push notification, filters the Extension Updates and Extensions pages by security level, and states the level in Site Reports, the Scheduled Update Summary, and the MCP server. The new Security Update Override setting installs security releases at or above a chosen level automatically, overriding the update preference, “Do nothing” included. Sites need version 1.2.2 or later of the Panopticon Connector for Joomla! to report security levels. [gh-1120]

**Expiry warnings and summaries.** SSL/TLS certificate expiry warnings were never sent on MariaDB, and domain name expiry warnings were never sent at all. Monthly Site Action Summary emails were always empty. All of these work again. [gh-1117] [gh-1119]

## This is the last release

2.6.0 is the final update to Panopticon, ever. 

I am discontinuing Akeeba Panopticon effective immediately, and I am archiving its repositories. Any emails about it will go unanswered. Any tickets about it will be closed without a reply.

AI-led issue discovery has made development a frantic race with the finish line moving away the further and faster you go. I have been trying my best to keep up with it for the past six months. I have worked myself ragged, pulling 16 hour days, and working over the weekends. I hoped this would get better. It only got worse. This pace is completely unsustainable. It has had an adverse effect on my physical and mental health. I had to put a stop to it.

Before you ask, no, making this a for-a-fee software would not solve anything either. Doing so would bind me to the draconian EU CRA compliance rules which come in full effect on 11 December 2027. This would require even more time spent on it due to the substantial compliance requirements, and I doubt it would stop the influx of AI-generated issues. Worse yet, any exploitable vulnerabilities would trigger the free security updates provision of the EU CRA which would give a disincentive to users considering the purchase of a subscription on the grounds that software this complex will most definitely have vulnerabilities every so often – and they'd probably be right. I would end up worse than I am now, with a lot more bureaucracy, and the threat of crippling fines over my head as well.

The only honest thing I can do is discontinue the software I do not make a living from – even more so when it requires a substantial and ongoing time investment, like Panopticon does.

Thank you for your support all these years.