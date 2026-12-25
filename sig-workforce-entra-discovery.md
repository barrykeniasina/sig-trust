# SIG Workforce · Phase 4A Entra discovery

25 December 2026 · Internal planning · Read-only snapshot

**Start with ministry filters in an HR review preview.** Company names give a useful starting point for almost all accounts. Only 31 accounts have a manager link, so a national reporting chart would leave 6,714 accounts without a supervisor relationship. Keep the live ICTS pilot scoped as it is.

## What the directory contains

The denominator is 6,745 enabled Microsoft Entra Member accounts. The tenant has 10,152 user accounts in total. These counts describe accounts. HR has yet to confirm which represent current employees.

| Graph field | Present | Missing | Coverage | Interpretation |
|---|---:|---:|---:|---|
| Company name | 6,669 | 76 | 98.87% | 48 labels spanning ministries, agencies and smaller units |
| Department | 5,045 | 1,700 | 74.80% | 1,840 labels, including 1,109 used once |
| Job title | 5,159 | 1,586 | 76.49% | 2,131 titles, useful for display |
| Manager | 31 | 6,714 | 0.46% | 18 distinct managers, all inside the enabled population |
| Employee ID | 0 | 6,745 | 0% | No values available for automatic HR matching |
| Office location | 5,705 | 1,040 | 84.58% | 2,255 labels, requiring a site and province lookup |
| Employee type | 1 | 6,744 | 0.01% | Insufficient for employee eligibility |

Both company and department were available on 5,043 accounts. **76 department labels occur under multiple companies.** Resolve departments within their approved parent organisation. Titles and office locations cannot establish a reporting line. No cycles appeared in the 31 visible links. A missing link can also indicate a legitimate top-level position.

## Ministry candidates

The rows follow [the workspace organisation reference](Ministry.md). Each row counts one corresponding company label, with manual interpretation of spelling and naming variations. For example, the Lands label spells Ministry as “Minitry”. This is a proposed crosswalk for review. Separate labels such as SIG ICT Services (104), Inland Revenue (191), Customs and Excise (153), Royal Solomon Islands Police Force (1,381) and Correctional Services (348) have not been rolled into ministry totals.

| Candidate ministry or office | Accounts | With department | With manager |
|---|---:|---:|---:|
| OPMC · Prime Minister and Cabinet | 158 | 148 | 0 |
| MAL · Agriculture and Livestock | 234 | 218 | 0 |
| MCILI · Commerce, Industry, Labour and Immigration | 175 | 174 | 0 |
| MCA · Communication and Aviation | 35 | 34 | 0 |
| MCT · Culture and Tourism | 56 | 55 | 0 |
| MEHRD · Education and Human Resources Development | 229 | 224 | 5 |
| MECDM · Environment, Climate Change, Disaster Management, Conservation and Meteorology | 156 | 143 | 0 |
| MoFT · Finance and Treasury | 240 | 179 | 3 |
| MFMR · Fisheries and Marine Resources | 206 | 202 | 5 |
| MFAET · Foreign Affairs and External Trade | 68 | 64 | 0 |
| MFR · Forestry and Research | 92 | 92 | 0 |
| MHMS · Health and Medical Services | 929 | 652 | 0 |
| MHA · Home Affairs | 28 | 28 | 0 |
| MID · Infrastructure Development | 123 | 120 | 0 |
| MJLA · Justice and Legal Affairs | 414 | 317 | 0 |
| MLHS · Lands, Housing and Survey | 107 | 97 | 2 |
| MMERE · Mines, Minerals, Energy and Rural Electrification | 91 | 58 | 0 |
| MNPDC · National Planning and Development Coordination | 43 | 41 | 0 |
| MPNSCS · Police, National Security and Correctional Services | 91 | 70 | 0 |
| MPGIS · Provincial Government and Institutional Strengthening | 431 | 368 | 2 |
| MPS · Public Service | 59 | 58 | 0 |
| MRD · Rural Development | 53 | 53 | 0 |
| MTGPEA · Traditional Governance, Peace and Ecclesiastical Affairs | 41 | 40 | 0 |
| MWYCFA · Women, Youth, Children and Family Affairs | 41 | 31 | 0 |

The 24 labels cover 4,100 accounts. Another 2,569 have other labels and 76 have none. An agency label may be correct even when it differs from its parent ministry.

## Group coverage

**ServicelyUsers** contains 7,088 user objects including nested membership. Of these, 6,424 are in the audit population across 45 populated company labels. It covers 95.24% of enabled members, misses 321 and contains 664 users outside this population. The omissions include 50 accounts labelled SIG ICT Services and 35 labelled Finance and Treasury. Confirm eligibility independently with HR.

The earlier scan counted all 2,705 groups visible to the Graph connection. None covered every enabled member. The following comparison checks selected staff groups against one company label per row. “Both” means the account has that label and belongs to that group. The two difference columns describe review candidates, which can include legitimate shared services, subunits and transfers. Accounts may belong to multiple groups.

| Entra group | Enabled members | Both | Group only | Label only |
|---|---:|---:|---:|---:|
| ICTSU-GrpIT | 71 | 54 | 17 | 50 |
| SIGICTS-ALLSTAFF-M365 | 51 | 49 | 2 | 55 |
| MOFT-IRD-ALLSTAFF-DL | 182 | 181 | 1 | 10 |
| MAL-ALLSTAFF-DL | 178 | 176 | 2 | 58 |
| MCILI-ALLSTAFF-DL | 161 | 161 | 0 | 14 |
| MCA-ALLSTAFF-DL | 31 | 30 | 1 | 5 |
| MCT-ALLSTAFF-DL | 46 | 46 | 0 | 10 |
| MEHRD-ALLSTAFF-DL | 148 | 131 | 17 | 98 |
| MECDM-ALLSTAFF-DL | 97 | 92 | 5 | 64 |
| MOFT-ALLSTAFF-DL | 540 | 183 | 357 | 57 |
| MFMR-ALLSTAFF-DL | 195 | 191 | 4 | 15 |
| MFAET-ALLSTAFF-DL | 65 | 65 | 0 | 3 |
| MHMS-ALL MINISTRY STAFF | 871 | 847 | 24 | 82 |
| MHA-ALLSTAFF-DL | 28 | 26 | 2 | 2 |
| MID-ALLSTAFF-DL | 100 | 95 | 5 | 28 |
| MJLA-ALLSTAFF-DL | 35 | 35 | 0 | 379 |
| MLHS-ALLSTAFF-DL | 95 | 94 | 1 | 13 |
| MMERE-ALLSTAFF-DL | 79 | 77 | 2 | 14 |
| MNPDC-ALLSTAFF-DL | 40 | 39 | 1 | 4 |
| MPNSCS-ALLSTAFF-DL | 64 | 60 | 4 | 31 |
| MPGIS-ALLSTAFF-DL | 194 | 183 | 11 | 248 |
| MPS-ALLSTAFF-DL | 62 | 52 | 10 | 7 |
| MRD-ALLSTAFF-DL | 41 | 39 | 2 | 14 |
| MTGPEA-ALLSTAFF-DL | 39 | 39 | 0 | 2 |
| MWYCFA-ALLSTAFF-DL | 38 | 37 | 1 | 4 |

No exact OPMC-ALLSTAFF-DL or MFR-ALLSTAFF-DL match was found. Other naming conventions may exist. The ICTSU-GrpIT pilot spans 12 company labels and has 14 manager links. The separate SIG ICT Services label has 12 manager links across 104 accounts.

## Recommended next pilot

1. Ask Fisheries and Marine Resources HR to validate the **MFMR** roster. Its 206 labelled accounts include 202 with departments. Review the four group-only and 15 label-only accounts and compare the full set against an independent HR roster, including anyone absent from both sources. Only five manager links are available.
2. Maintain approved company aliases and group IDs against the organisation tree. Keep source membership separate from primary placement. Queue unknown or conflicting placements for HR. Retain tenant and object ID for identity and require HR confirmation for employee links.
3. Enforce reviewer scope on the server for search, counts, exports and reporting edges before opening ministry access. Display missing managers as unresolved pending HR confirmation. Keep approval routing and login privileges independent of directory data.
4. Validate the pilot against HR totals and confirmed supervisors before expanding. Track missing fields and group differences on scheduled refreshes.

## Method and limits

The local reporting connection read paged Microsoft Graph users filtered to enabled Member accounts, selected the six profile fields above plus object ID and expanded the manager relationship for ID only. Repeated reads produced the same coverage totals. Values were trimmed, whitespace collapsed and case normalised. Group comparisons intersected transitive user IDs with the enabled population in memory. No individual records were saved to this report or imported into Workforce.

These are values visible to the reporting connection at the time of the audit. Blank or unavailable fields warrant confirmation with directory administrators. Reads can reflect changes at different times. [Microsoft Graph group listing](https://learn.microsoft.com/en-us/graph/api/group-list?view=graph-rest-1.0) excludes dynamic distribution groups. No HR roster was used.
