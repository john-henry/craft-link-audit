# Accessibility statement for Link Audit

Link Audit is a plugin for Craft CMS 5. This statement sets out how accessible it is, what I know is wrong with it, and how to tell me about anything else.

## What this covers

This statement covers Link Audit 1.0.0:

- the control panel screens: the Overview, the Links screen with its Broken, Redirects, Unverifiable, No Answer and Ignored lists, and the single URL report
- the settings pages and the Broken Links dashboard widget
- the Link Audit panel on the entry edit screen

It doesn't cover:

- Craft's own control panel, which Craft reports on at https://craftcms.com/accessibility
- your site's own templates and content

## The standard I'm working to

WCAG 2.2 level AA. Link Audit adds to the Craft control panel, which is an authoring tool, so I also follow ATAG 2.0 Part A where it applies to the parts Link Audit adds. Craft itself works to the same standards and publishes its own reports at https://craftcms.com/accessibility, but those reports don't cover plugins.

## How far it meets it

I believe it meets WCAG 2.2 AA. The review for 1.0.0 found three issues, and this version fixes all three:

- the tick box on each row of the Links screen couldn't be reached or ticked from the keyboard, so the bulk actions were mouse only
- the Filter panel was announced as a dialog by its button but had no role or name of its own
- on a narrow screen, or zoomed right in, the History table pushed the whole Overview sideways; now only the table scrolls

It hasn't been tested with assistive technology yet, though, so I'm not claiming full conformance until it has.

## How it was checked

Last checked in December 2026, for 1.0.0:

- A review of the control panel templates, scripts and stylesheets against WCAG 2.2 AA, including the WAI-ARIA Authoring Practices for any custom widgets. The September review covered everything up to 1.0.0-beta.8; this one went through what's new or changed since.
- An automated scan with axe-core of all fifteen screens: the Overview, the five lists, a URL's page, the six settings tabs, the dashboard widget and the entry panel. Nothing was flagged in Link Audit's own parts.
- Keyboard testing of the Filter panel and the row tick boxes, with automated browser tests now covering both so they stay working.
- Reflow at 320 pixels wide, the same as 400% zoom on a normal screen, on the Overview, the lists, a URL's page and the settings.
- Contrast measured in the browser for the new parts of the Overview: the pages to fix, the causes and the History chart.
- Not done yet: testing with screen readers (NVDA, JAWS and VoiceOver) or speech input. This statement will be updated once that's done.

## Known issues

None known in Link Audit right now. If you come across one, please tell me (see below).

At 320 pixels wide, Craft's own Dashboard and entry edit screen still scroll sideways. The Link Audit widget and panel inside them fit, so that's one for Craft rather than this plugin.

## Tell me about a problem

If something in Link Audit is hard or impossible for you to use, open an issue at https://github.com/john-henry/craft-link-audit/issues and put "Accessibility" in the title. Say which screen you were on, what you were trying to do, and which browser and assistive technology you use, if any. I aim to reply within five working days.

## Last reviewed

4 December 2026, for version 1.0.0.
