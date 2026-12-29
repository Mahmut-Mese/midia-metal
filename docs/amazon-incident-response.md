# Midia Metal UK Amazon incident response plan

**Draft for approval.** Complete the contact table, agree out-of-hours cover and test the reporting route before adoption. Keep the approved copy and completed records in restricted storage outside the source repository.

| Plan version | Approved by | Approval date | Last exercise | Next review |
| --- | --- | --- | --- | --- |
| _____ | _____ | _____ | _____ | _____ |

## When to act

Start this plan as soon as anyone detects or suspects unauthorised access, disclosure, loss, alteration or misuse involving Amazon information or the systems that handle it. This includes non-personal data such as product listings, prices, stock and seller reports. It also covers credentials, order and refund data, customer details, shipping labels, logs, backups and copies held by suppliers.

**Email security@amazon.com immediately and within 24 hours of detection, including when the impact is uncertain.** Record the first signal in UTC. Do not wait for a confirmed breach, a full investigation, a support reply or management approval. The deadline runs through weekends and holidays.

## Who acts

| Role | Responsibility | Lead and contact | Backup and contact |
| --- | --- | --- | --- |
| Incident lead | Open the record, coordinate decisions, send Amazon reports and authorise recovery | _____ | _____ |
| Technical lead | Contain access, preserve evidence, investigate and restore services | _____ | _____ |
| Privacy lead | Assess risks to people, coordinate legal advice and handle statutory notices | _____ | _____ |
| Operations lead | Check seller activity, coordinate suppliers and reconcile orders and stock | _____ | _____ |

The person who detects the problem must contact the incident lead immediately through a trusted channel. If unavailable, call the backup, then the duty manager. If no lead responds promptly, the person who detected it must send the initial Amazon report from a trusted account and continue escalating. Use a separate device and communication channel if a work account may be compromised.

## First response

1. Record the first alert, time detected, affected systems, suspected information types and what remains unknown. Set the Amazon deadline and name the person sending the report. Start containment and reporting in parallel.
2. Isolate affected devices or services. Suspend affected accounts, revoke sessions and compromised seller grants, and rotate exposed secrets from a clean device. Ask relevant suppliers to contain access and preserve logs.
3. Pause affected Amazon synchronisation, publishing, dispatch and account checks. Verify that running jobs have stopped. Check live offers, stock changes, dispatches and outstanding orders directly in Seller Central. Pausing local jobs leaves existing offers on sale.
4. Preserve relevant audit events, hosting logs, seller activity, deployment records and alerts before they expire. Keep originals intact in restricted, encrypted storage. Record who collected each item, when, its source, integrity checksum and each transfer. Work from copies. Keep sensitive material out of ordinary tickets, email and chat.
5. Send the initial report. Record delivery evidence and any Amazon reference. If delivery fails, retry immediately using a trusted alternative mailbox and escalate through Amazon support. Send corrections and updates as facts emerge, with a time for the next update.

### Initial email template

**To** security@amazon.com

**Subject** Midia Metal UK | Suspected Amazon information incident | [case reference]

> We detected [brief observation] at [date and time UTC] affecting [application or service]. The suspected period is [time range or unknown]. The information potentially affected includes [categories and estimated volume or unknown]. We are still assessing [uncertainties and possible impact].
>
> We have [containment actions taken] and are [next actions]. We will update you by [date and time UTC]. Please confirm receipt and advise how to share any required evidence securely. Our incident contact is [duty contact and trusted reply route].

### Support ticket wording

Use the authenticated support portal for assistance in addition to the security email. Choose wording that reflects the actual delivery status.

> Midia Metal UK is investigating a possible incident affecting [service]. Our reference is [case reference]. We detected it at [UTC time]. Our report to security@amazon.com [was sent at UTC time / had a delivery failure and is being retried]. Please escalate to the security team, preserve relevant service records and confirm the secure route for follow-up.

Omit credentials, tokens, raw logs, customer details and order identifiers from both messages.

## UK privacy assessment

The privacy lead must assess UK data protection duties separately. Record when Midia Metal became aware of a personal data breach, its likely effects on people and the reasons for each notification decision.

- As controller, notify the Information Commissioner's Office without undue delay and, where feasible, within 72 hours of awareness unless the breach is unlikely to result in a risk to people's rights and freedoms. Provide available facts first and explain any delay.
- Where the breach is likely to pose a high risk, inform affected people without undue delay in clear language, subject to applicable legal exceptions. Include practical protective steps and a contact point.
- As processor, notify the relevant controller without undue delay. Check contractual deadlines and other applicable reporting duties. Document all personal data breaches, including those that do not require notification.

## Recovery and review

Remove the cause, verify new access controls, restore from trusted copies where needed and check for further unauthorised activity. Reconcile seller changes and open orders before resuming writes. Record the incident lead's approval, restore one function at a time and watch for recurrence. Send Amazon a closing update with the impact, cause, remediation and outstanding work.

Review the incident with all leads. Assign corrective actions with due dates and verify completion. Review and exercise this plan **at least every six months**, after an incident and after material changes. Confirm contacts, supplier escalation routes and reporting deadlines. Use fictional data for exercises and keep simulated notices unsent.

## Blank records

Copy these tables into the restricted incident file. Use UTC for all times and add rows as required.

| Incident record | Entry |
| --- | --- |
| Case reference, reporter and assigned leads | _____ |
| First detection, source and suspected incident window | _____ |
| Systems, information types, approximate volumes and unknowns | _____ |
| Amazon deadline, sender, time sent, delivery evidence and reference | _____ |
| Privacy awareness time, risk assessment, decisions and deadlines | _____ |
| Containment, cause, impact and corrective actions | _____ |
| Recovery tests, authorisation, monitoring and closure | _____ |

| Time | Action, decision or notification | Owner or recipient | Evidence reference and next update |
| --- | --- | --- | --- |
| _____ | _____ | _____ | _____ |

| Evidence ID and source | Collector and time | Checksum and secure location | Access, transfers and retention review |
| --- | --- | --- | --- |
| _____ | _____ | _____ | _____ |

| Review or exercise date | Participants and findings | Action owner and due date | Completion evidence and next review |
| --- | --- | --- | --- |
| _____ | _____ | _____ | _____ |
