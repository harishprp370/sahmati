# DPDP for developers

A developer's tour of India's **Digital Personal Data Protection Act, 2023** (the Act) and the **DPDP Rules, 2025** (the Rules): what they ask of the software you build, and what you'd need to build to answer them.

::: warning Not legal advice
This is a plain-language summary for engineers, checked against the Act as published in the Gazette of India (Act 22 of 2023) and the Rules notified on 13 November 2025 (G.S.R. 846(E)). It leaves things out. Check the official texts and get legal advice for your situation.
:::

## When it applies

| Date | What applies |
|---|---|
| 11 August 2023 | The Act is passed |
| 13 November 2025 | The Rules are notified. Definitions and the Data Protection Board are in force |
| 13 November 2026 | Consent Managers (Rule 4) |
| **13 May 2027** | **Almost everything else**: notice, security, breaches, retention, contact, children, rights, Significant Data Fiduciaries |

If you build for Indian users, 13 May 2027 is the date to plan for.

## Does it apply to my app?

Yes, if you process **digital personal data** (including paper records you digitise) in India, or process it abroad to offer goods or services to people in India (s.3). Personal data is any data about an identifiable individual (s.2(t)): names, emails, phone numbers, addresses, device ids, order history, location.

It doesn't apply to data used for purely personal or domestic purposes, or data the person made public themselves.

## The words

| Act says | You'd say |
|---|---|
| Data Principal | The user, customer or person the data is about. For a child, also the parent |
| Data Fiduciary | Your company: you decide why and how data is processed |
| Data Processor | Your vendors who process data for you: email, payments, cloud, analytics, CRM |
| Processing | Anything you do with data, including storing, sharing, restricting and erasing (s.2(x)) |
| Specified purpose | The purpose you told the person about in the notice |
| The Board | The Data Protection Board of India, which handles complaints and penalties |
| Significant Data Fiduciary | A large or sensitive fiduciary the government designates, with extra duties |

## 1. Every use of data needs a reason

You may process personal data only for a lawful purpose, **with consent** or for a **legitimate use** (s.4). Legitimate uses (s.7) include data the person gave you voluntarily for a purpose they know about (an address for delivery), legal obligations, court orders, medical emergencies and employment.

**Build:** a list of your purposes, each with its basis and the data items it uses. Only collect what each purpose needs (s.6(1)).

## 2. Tell people before you ask

With or before asking for consent, give a **notice** (s.5, Rule 3) that stands on its own, in clear language, with:

- an itemised list of the personal data, and the purpose for each;
- what goods, services or uses that enables;
- how to withdraw consent, how to exercise rights, and how to complain to the Board.

People must be able to read it in English or any language in the Eighth Schedule of the Constitution.

**Build:** versioned notices you can point back to. If people consented **before** the Act applied, send them a notice as soon as reasonably practicable (s.5(2)).

## 3. Consent you can prove

Consent must be free, specific, informed, unconditional and unambiguous, by a clear affirmative action (s.6(1)). In practice:

- **No pre-ticked boxes**, and no "by using this site you agree".
- **One choice per purpose**, not one box for everything.
- **Withdrawal as easy as giving** (s.6(4)). When someone withdraws, stop, and make your processors stop (s.6(6)).
- **You must prove** that you gave notice and got consent (s.6(10)).

**Build:** an append-only record of every grant, denial and withdrawal, tied to the notice version shown; consent checks before each use; a page where people can withdraw.

## 4. Children are different

Anyone under 18 is a child. You need **verifiable consent from a parent** before processing a child's data, and you must check the parent is an identifiable adult, for example from details you already hold or through DigiLocker (s.9(1), Rule 10). You may not track, behaviourally monitor, or target ads at children (s.9(3)), unless an exemption in the Fourth Schedule applies (Rule 12).

**Build:** a way to mark a child, link a verified guardian, and block tracking and ad purposes for children.

## 5. People have rights, with a deadline

People can ask you to:

- **Access** their data: a summary of what you hold and how you use it, **and who you shared it with** (s.11);
- **Correct, complete, update or erase** it (s.12);
- **Raise a grievance**, which they must try with you before going to the Board (s.13);
- **Nominate** someone to act for them on death or incapacity (s.14).

Publish how to make a request, what identifier you need, and your **response period, at most 90 days** (Rule 14). Every answer must include the contact of your DPO or someone who can answer (Rule 9).

**Build:** a request queue with due dates; exports that include sharing records; erasure across every place the data lives.

## 6. Keep some data, erase the rest

Erase personal data when consent is withdrawn or the purpose is served, and make processors erase too, **unless a law requires you to keep it** (s.8(7)). Tax, GST and KYC rules often do.

The Rules add a floor: keep personal data, **traffic data and processing logs for at least one year** from processing (Rule 8(3)), even if the person deletes their account. Large e-commerce, gaming and social media platforms must also erase data of people inactive for **three years**, warning them **48 hours** before (Rule 8(1), Third Schedule).

**Build:** "erase" as restrict now, keep what is held (one-year logs, legal holds) and erase it when the hold ends. Log why each piece was kept.

## 7. Secure it, and admit breaches

Take reasonable security safeguards (s.8(5), Rule 6): encryption, masking or tokens; access control; **logs of access to personal data, kept for a year**; backups; security terms in processor contracts.

A breach includes unauthorised disclosure **and loss of access** (s.2(u)). When one happens (Rule 7):

- tell **each affected person** without delay: what happened, the likely consequences, what you're doing, what they can do, and who to contact;
- tell **the Board** without delay, and send a detailed report **within 72 hours** of becoming aware.

**Build:** a breach register with the 72-hour clock, a record of who was told, and a report you can send.

## 8. You're responsible for your vendors

You stay responsible for what processors do with your data (s.8(1)), and may only use them under a contract (s.8(2)).

**Build:** a list of processors, which purposes and data they get, and a way to tell them about withdrawals and erasures.

## Penalties

| Failure | Up to |
|---|---|
| Reasonable security safeguards (s.8(5)) | ₹250 crore |
| Breach notification (s.8(6)) | ₹200 crore |
| Children (s.9) | ₹200 crore |
| Significant Data Fiduciary duties (s.10) | ₹150 crore |
| Anything else | ₹50 crore |

## Checklist

- List every purpose, its basis and data items
- Publish notices, in the languages your users read
- Ask for consent per purpose, unticked, and record it
- Check consent before each use; make withdrawal one click
- Send notices to people who consented before 13 May 2027
- Handle children: guardians, no tracking or targeted ads
- Publish how to make requests, the identifier needed, and a response period of 90 days or less
- Answer access requests with sharing records; erase across every system
- Keep logs a year; record legal holds; erase when holds end
- Log access to personal data; encrypt or mask sensitive fields
- Keep a breach register; be ready to report within 72 hours
- List processors and tell them about withdrawals and erasures
- Publish your DPO or contact everywhere

Sahmati covers most of these as code. See [Introduction](/guide/introduction) for what maps to what, or start with [Laravel](/guide/laravel), [Node.js](/guide/node) or [Next.js](/guide/next).

## Read the law

- [The Act on India Code](https://www.indiacode.nic.in/) (search "Digital Personal Data Protection Act, 2023")
- [The DPDP Rules, 2025 on the MeitY website](https://www.meity.gov.in/) or the [Gazette of India](https://egazette.gov.in/) (G.S.R. 846(E))
