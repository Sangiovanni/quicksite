# Security policy

QuickSite is made by one person. This page says which versions get security fixes, how to report a security problem in private, and what happens after you do.

## Which versions get fixes

**The latest release, and only that one.** Until 1.0.0 is out, that is the latest beta. An older version gets no fix of its own: update to the latest one.

The version you run is in the `VERSION` file at the root of your installation, and at the bottom of the admin panel. The latest one is on the [releases page](https://github.com/Sangiovanni/quicksite/releases).

A website built with QuickSite is a copy, made with the version that built it. When the release notes say that a fix concerns built sites, update QuickSite, build your site again, and put the new build online.

## How to report a problem

**Please do not open a public issue, a pull request or a discussion about it.** Everyone could read it before there is a fix.

Use GitHub's private vulnerability reporting: **[report a security problem](https://github.com/Sangiovanni/quicksite/security/advisories/new)** (or, on the repository's page, *Security*, then *Report a vulnerability*). You need a GitHub account. The report is private, between you and the maintainer. It is the only way to report a security problem.

If you are not sure that it is a security problem, report it that way too.

### What to put in the report

- The version of QuickSite, and the version of PHP and the web server if they matter.
- What somebody could do with it, and what they need first: an account, a role in a project, or nothing but the address of a site.
- The steps that show it, as few as you can.
- The file and the line, if you found them.

An idea for the fix is welcome, in words. Code follows the same rule as any other contribution: see *Contributing* in the [README](README.md#contributing).

Please test on an installation of your own, never on somebody else's site or data.

## What happens then

1. I read the report and answer you there. I work on QuickSite alone, so I promise no delay. If you have had no answer after two weeks, write again in the same report.
2. I check the problem and tell you what I found: whether I see it too, and what I plan to do.
3. The fix comes out in a new release. Its notes say what was fixed and what you have to do.
4. You are thanked by name in the release notes, **if you want to be**. Say so in the report, with the name to use. Otherwise your name is not published.

There is no reward in money.

## What to keep private, and until when

Please keep the problem and its details to yourself until a release with the fix is out. After that, you are free to write about it.

If that takes longer than you think is right, tell me in the report before you publish anything, so that we can agree on a date.
