# Control and candidate on the same people

The primary pool contains the original language mix. EN and AR denote
separate translations of all 100 people. In each table, Control is production
scoring and Candidate is the frozen 8B candidate. Both receive aligned bilingual
roles. Percentages use the counts shown. Deltas are candidate minus control
in percentage points with descriptive paired 95% limits in brackets.

## Ranking

A correct recommendation can be any labelled acceptable role. Raw ranks
use every eligible option. Filtered ranks apply the inclusive gate. The
last columns count suppressed correct edges and empty lists among rankable
people. MRR uses the same denominator as top-1.

| Pool | Arm | Raw first | Raw three | Raw MRR | Filtered first | Filtered three | MRR | Suppressed | Empty |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Primary structured | Control | 81/84 | 84/84 | 0.982 | 80/84 (95.2%) | 82/84 (97.6%) | 0.964 | 25/128 | 2/84 |
| Primary structured | Candidate | 81/84 | 84/84 | 0.982 | 79/84 (94.0%) | 81/84 (96.4%) | 0.952 | 27/128 | 3/84 |
| Primary documents | Control | 77/79 | 79/79 | 0.987 | 68/79 (86.1%) | 69/79 (87.3%) | 0.867 | 38/122 | 10/79 |
| Primary documents | Candidate | 77/79 | 79/79 | 0.987 | 57/79 (72.2%) | 58/79 (73.4%) | 0.728 | 52/122 | 21/79 |
| Paired EN structured | Control | 82/84 | 84/84 | 0.988 | 81/84 (96.4%) | 82/84 (97.6%) | 0.970 | 23/128 | 1/84 |
| Paired EN structured | Candidate | 82/84 | 84/84 | 0.988 | 80/84 (95.2%) | 81/84 (96.4%) | 0.958 | 23/128 | 3/84 |
| Paired AR structured | Control | 81/84 | 84/84 | 0.982 | 80/84 (95.2%) | 82/84 (97.6%) | 0.964 | 27/128 | 2/84 |
| Paired AR structured | Candidate | 81/84 | 84/84 | 0.982 | 79/84 (94.0%) | 81/84 (96.4%) | 0.952 | 30/128 | 3/84 |
| Paired EN documents | Control | 78/80 | 80/80 | 0.988 | 68/80 (85.0%) | 69/80 (86.2%) | 0.856 | 39/123 | 10/80 |
| Paired EN documents | Candidate | 78/80 | 80/80 | 0.988 | 58/80 (72.5%) | 59/80 (73.8%) | 0.731 | 51/123 | 21/80 |
| Paired AR documents | Control | 77/79 | 79/79 | 0.987 | 66/79 (83.5%) | 66/79 (83.5%) | 0.835 | 44/122 | 12/79 |
| Paired AR documents | Candidate | 77/79 | 79/79 | 0.987 | 51/79 (64.6%) | 51/79 (64.6%) | 0.646 | 63/122 | 27/79 |

## Placement

Precision uses every assignment. Coverage includes any assignment to a placeable person, even an unacceptable one. Yield counts acceptable assignments over all placeable people. Correct non-placements use the non-placeable group. Deficit is the total shortfall against minimum seats.

### Limited seats

| Pool | Arm | Precision | Coverage | Yield | Correct non-placements | Deficit |
| --- | --- | --- | --- | --- | --- | --- |
| Primary structured | Control | 59/61 (96.7%) | 61/84 (72.6%) | 59/84 (70.2%) | 16/16 (100.0%) | 0 |
| Primary structured | Candidate | 57/59 (96.6%) | 59/84 (70.2%) | 57/84 (67.9%) | 16/16 (100.0%) | 0 |
| Primary documents | Control | 55/60 (91.7%) | 60/84 (71.4%) | 55/84 (65.5%) | 16/16 (100.0%) | 0 |
| Primary documents | Candidate | 48/53 (90.6%) | 53/84 (63.1%) | 48/84 (57.1%) | 16/16 (100.0%) | 0 |
| Paired EN structured | Control | 59/61 (96.7%) | 61/84 (72.6%) | 59/84 (70.2%) | 16/16 (100.0%) | 0 |
| Paired EN structured | Candidate | 57/59 (96.6%) | 59/84 (70.2%) | 57/84 (67.9%) | 16/16 (100.0%) | 0 |
| Paired AR structured | Control | 58/60 (96.7%) | 60/84 (71.4%) | 58/84 (69.0%) | 16/16 (100.0%) | 0 |
| Paired AR structured | Candidate | 57/59 (96.6%) | 59/84 (70.2%) | 57/84 (67.9%) | 16/16 (100.0%) | 0 |
| Paired EN documents | Control | 53/60 (88.3%) | 60/84 (71.4%) | 53/84 (63.1%) | 16/16 (100.0%) | 0 |
| Paired EN documents | Candidate | 48/53 (90.6%) | 53/84 (63.1%) | 48/84 (57.1%) | 16/16 (100.0%) | 0 |
| Paired AR documents | Control | 53/55 (96.4%) | 55/84 (65.5%) | 53/84 (63.1%) | 16/16 (100.0%) | 0 |
| Paired AR documents | Candidate | 46/49 (93.9%) | 49/84 (58.3%) | 46/84 (54.8%) | 16/16 (100.0%) | 0 |

### Ample seats

| Pool | Arm | Precision | Coverage | Yield | Correct non-placements | Deficit |
| --- | --- | --- | --- | --- | --- | --- |
| Primary structured | Control | 80/83 (96.4%) | 82/84 (97.6%) | 80/84 (95.2%) | 15/16 (93.8%) | 0 |
| Primary structured | Candidate | 79/81 (97.5%) | 81/84 (96.4%) | 79/84 (94.0%) | 16/16 (100.0%) | 0 |
| Primary documents | Control | 68/70 (97.1%) | 69/84 (82.1%) | 68/84 (81.0%) | 15/16 (93.8%) | 0 |
| Primary documents | Candidate | 57/58 (98.3%) | 58/84 (69.0%) | 57/84 (67.9%) | 16/16 (100.0%) | 0 |
| Paired EN structured | Control | 81/84 (96.4%) | 83/84 (98.8%) | 81/84 (96.4%) | 15/16 (93.8%) | 0 |
| Paired EN structured | Candidate | 80/81 (98.8%) | 81/84 (96.4%) | 80/84 (95.2%) | 16/16 (100.0%) | 0 |
| Paired AR structured | Control | 80/82 (97.6%) | 82/84 (97.6%) | 80/84 (95.2%) | 16/16 (100.0%) | 0 |
| Paired AR structured | Candidate | 79/81 (97.5%) | 81/84 (96.4%) | 79/84 (94.0%) | 16/16 (100.0%) | 0 |
| Paired EN documents | Control | 68/71 (95.8%) | 70/84 (83.3%) | 68/84 (81.0%) | 15/16 (93.8%) | 0 |
| Paired EN documents | Candidate | 58/59 (98.3%) | 59/84 (70.2%) | 58/84 (69.0%) | 16/16 (100.0%) | 0 |
| Paired AR documents | Control | 66/67 (98.5%) | 67/84 (79.8%) | 66/84 (78.6%) | 16/16 (100.0%) | 0 |
| Paired AR documents | Candidate | 51/52 (98.1%) | 52/84 (61.9%) | 51/84 (60.7%) | 16/16 (100.0%) | 0 |

## Change from control

The first two columns use rankable people. Placement comparisons use the indicated capacity. Precision allows different assignment denominators.

| Pool | Top-1 | Top-3 | Limited precision | Limited coverage | Ample coverage |
| --- | --- | --- | --- | --- | --- |
| Primary structured | -1.19 [-7.36, +5.07] | -1.19 [-7.36, +5.07] | -0.11 [-0.51, +0.10] | -2.38 [-11.12, +6.79] | -1.19 [-7.36, +5.07] |
| Primary documents | -13.92 [-24.98, -1.06] | -13.92 [-24.98, -1.06] | -1.10 [-6.48, +4.04] | -8.33 [-19.17, +3.67] | -13.10 [-23.58, -0.98] |
| Paired EN structured | -1.19 [-7.36, +5.07] | -1.19 [-7.36, +5.07] | -0.11 [-0.44, +0.00] | -2.38 [-9.32, +4.88] | -2.38 [-9.32, +4.88] |
| Paired AR structured | -1.19 [-7.36, +5.07] | -1.19 [-7.36, +5.07] | -0.06 [-0.45, +0.22] | -1.19 [-10.94, +8.75] | -1.19 [-7.36, +5.07] |
| Paired EN documents | -12.50 [-23.18, -0.18] | -12.50 [-23.18, -0.18] | +2.23 [-1.61, +7.55] | -8.33 [-19.17, +3.67] | -13.10 [-23.58, -0.98] |
| Paired AR documents | -18.99 [-30.88, -4.75] | -18.99 [-30.88, -4.75] | -2.49 [-9.52, +3.60] | -7.14 [-18.98, +5.63] | -17.86 [-29.18, -4.43] |

## Primary language groups

These groups compete in the same solve and contain different people. Use the paired rows for the five-point comparison.

| Input | Group | Arm | Filtered first | Filtered three | Limited precision | Limited coverage | Ample precision | Ample coverage |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| structured | English | Control | 31/32 (96.9%) | 31/32 (96.9%) | 26/27 (96.3%) | 27/32 (84.4%) | 31/32 (96.9%) | 31/32 (96.9%) |
| structured | English | Candidate | 31/32 (96.9%) | 31/32 (96.9%) | 25/26 (96.2%) | 26/32 (81.2%) | 31/31 (100.0%) | 31/32 (96.9%) |
| structured | Arabic | Control | 23/25 (92.0%) | 24/25 (96.0%) | 14/14 (100.0%) | 14/25 (56.0%) | 23/24 (95.8%) | 24/25 (96.0%) |
| structured | Arabic | Candidate | 23/25 (92.0%) | 24/25 (96.0%) | 15/15 (100.0%) | 15/25 (60.0%) | 23/24 (95.8%) | 24/25 (96.0%) |
| structured | Bilingual | Control | 26/27 (96.3%) | 27/27 (100.0%) | 19/20 (95.0%) | 20/27 (74.1%) | 26/27 (96.3%) | 27/27 (100.0%) |
| structured | Bilingual | Candidate | 25/27 (92.6%) | 26/27 (96.3%) | 17/18 (94.4%) | 18/27 (66.7%) | 25/26 (96.2%) | 26/27 (96.3%) |
| documents | English | Control | 28/31 (90.3%) | 28/31 (90.3%) | 21/24 (87.5%) | 24/32 (75.0%) | 28/29 (96.6%) | 28/32 (87.5%) |
| documents | English | Candidate | 24/31 (77.4%) | 24/31 (77.4%) | 20/22 (90.9%) | 22/32 (68.8%) | 24/24 (100.0%) | 24/32 (75.0%) |
| documents | Arabic | Control | 16/23 (69.6%) | 16/23 (69.6%) | 15/15 (100.0%) | 15/25 (60.0%) | 16/16 (100.0%) | 16/25 (64.0%) |
| documents | Arabic | Candidate | 14/23 (60.9%) | 14/23 (60.9%) | 12/12 (100.0%) | 12/25 (48.0%) | 14/14 (100.0%) | 14/25 (56.0%) |
| documents | Bilingual | Control | 24/25 (96.0%) | 25/25 (100.0%) | 19/21 (90.5%) | 21/27 (77.8%) | 24/25 (96.0%) | 25/27 (92.6%) |
| documents | Bilingual | Candidate | 19/25 (76.0%) | 20/25 (80.0%) | 16/19 (84.2%) | 19/27 (70.4%) | 19/20 (95.0%) | 20/27 (74.1%) |

## Point estimates and uncertainty

Wilson 95% limits are percentages. The three letters record whether the top-1, top-3 and limited precision estimates clear 85%, 95% and 85% respectively. P means pass and F means fail.

| Pool | Arm | Top-1 interval | Top-3 interval | Precision interval | Coverage interval | Point tests |
| --- | --- | --- | --- | --- | --- | --- |
| Primary structured | Control | 88.4–98.1 | 91.7–99.3 | 88.8–99.1 | 62.3–81.0 | P/P/P |
| Primary structured | Candidate | 86.8–97.4 | 90.0–98.8 | 88.5–99.1 | 59.8–79.0 | P/P/P |
| Primary documents | Control | 76.8–92.0 | 78.2–93.0 | 81.9–96.4 | 61.0–80.0 | P/F/P |
| Primary documents | Candidate | 61.4–80.8 | 62.8–81.9 | 79.7–95.9 | 52.4–72.6 | F/F/P |
| Paired EN structured | Control | 90.0–98.8 | 91.7–99.3 | 88.8–99.1 | 62.3–81.0 | P/P/P |
| Paired EN structured | Candidate | 88.4–98.1 | 90.0–98.8 | 88.5–99.1 | 59.8–79.0 | P/P/P |
| Paired AR structured | Control | 88.4–98.1 | 91.7–99.3 | 88.6–99.1 | 61.0–80.0 | P/P/P |
| Paired AR structured | Candidate | 86.8–97.4 | 90.0–98.8 | 88.5–99.1 | 59.8–79.0 | P/P/P |
| Paired EN documents | Control | 75.6–91.2 | 77.0–92.1 | 77.8–94.2 | 61.0–80.0 | P/F/P |
| Paired EN documents | Candidate | 61.9–81.1 | 63.2–82.1 | 79.7–95.9 | 52.4–72.6 | F/F/P |
| Paired AR documents | Control | 73.9–90.1 | 73.9–90.1 | 87.7–99.0 | 54.8–74.8 | F/F/P |
| Paired AR documents | Candidate | 53.6–74.2 | 53.6–74.2 | 83.5–97.9 | 47.7–68.3 | F/F/P |

## Paired language comparisons

Signed English minus Arabic differences with conservative 95% limits. Directional counts give English-only and Arabic-only successes. Each person contributes once per comparison.

| Input | Arm | Endpoint | EN | AR | EN only | AR only | Gap in points |
| --- | --- | --- | --- | --- | --- | --- | --- |
| structured | Control | top1 | 81/84 | 80/84 | 1/84 | 0/84 | +1.19 [-5.07, +7.36] |
| structured | Control | top3 | 82/84 | 82/84 | 0/84 | 0/84 | +0.00 [-5.08, +5.08] |
| structured | Control | limited coverage | 61/84 | 60/84 | 6/84 | 5/84 | +1.19 [-12.23, +14.47] |
| structured | Control | ample coverage | 83/84 | 82/84 | 1/84 | 0/84 | +1.19 [-5.07, +7.36] |
| structured | Candidate | top1 | 80/84 | 79/84 | 1/84 | 0/84 | +1.19 [-5.07, +7.36] |
| structured | Candidate | top3 | 81/84 | 81/84 | 0/84 | 0/84 | +0.00 [-5.08, +5.08] |
| structured | Candidate | limited coverage | 59/84 | 59/84 | 6/84 | 6/84 | +0.00 [-13.83, +13.83] |
| structured | Candidate | ample coverage | 81/84 | 81/84 | 0/84 | 0/84 | +0.00 [-5.08, +5.08] |
| documents | Control | top1 | 67/79 | 66/79 | 2/79 | 1/79 | +1.27 [-7.59, +9.88] |
| documents | Control | top3 | 68/79 | 66/79 | 3/79 | 1/79 | +2.53 [-7.20, +11.80] |
| documents | Control | limited coverage | 60/84 | 55/84 | 9/84 | 4/84 | +5.95 [-8.40, +19.61] |
| documents | Control | ample coverage | 70/84 | 67/84 | 4/84 | 1/84 | +3.57 [-6.30, +12.84] |
| documents | Candidate | top1 | 57/79 | 51/79 | 7/79 | 1/79 | +7.59 [-4.65, +18.70] |
| documents | Candidate | top3 | 58/79 | 51/79 | 8/79 | 1/79 | +8.86 [-3.88, +20.31] |
| documents | Candidate | limited coverage | 53/84 | 49/84 | 8/84 | 4/84 | +4.76 [-9.16, +18.12] |
| documents | Candidate | ample coverage | 59/84 | 52/84 | 8/84 | 1/84 | +8.33 [-3.67, +19.17] |

First-choice agreement and mean top-three Jaccard use nonempty filtered unions. Score differences are absolute over jointly eligible edges. Switches count assignment-status changes across all 100. Role changes use joint limited placements.

| Input | Arm | Mean / max score gap | Cutoff disagreements | Same first | Jaccard | Limited switches | Ample switches | Changed role |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| structured | Control | 0.01367 / 0.05153 (1125) | 33/1125 | 80/83 | 0.873 | 11/100 | 2/100 | 3/55 |
| structured | Candidate | 0.01847 / 0.07040 (1125) | 38/1125 | 76/81 | 0.872 | 12/100 | 0/100 | 1/53 |
| documents | Control | 0.01920 / 0.10195 (1043) | 25/1043 | 65/70 | 0.843 | 13/100 | 6/100 | 4/51 |
| documents | Candidate | 0.02697 / 0.15848 (1043) | 32/1043 | 49/59 | 0.754 | 12/100 | 9/100 | 4/45 |

## Extraction and review

Shared by both arms. Field scores require exact recovery of each present field. Missing includes unprocessed files. Rules and review pairs are counted before scripted decisions.

| Documents | Completed | OCR | Failed | Correct fields | Missing | Changed | Invented | Skills | Education | Experience | Projects |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Primary overall | 91/100 | 9/100 | 0/100 | 190/392 | 164/392 | 38/392 | 0/187 | 53/100 | 50/99 | 27/66 | 52/100 |
| Primary English | 38/40 | 2/40 | 0/40 | 85/153 | 46/153 | 22/153 | 0/84 | 25/40 | 23/40 | 11/24 | 23/40 |
| Primary Arabic | 26/30 | 4/30 | 0/30 | 50/113 | 56/113 | 7/113 | 0/57 | 14/30 | 14/30 | 8/18 | 14/30 |
| Primary Bilingual | 27/30 | 3/30 | 0/30 | 55/126 | 62/126 | 9/126 | 0/46 | 14/30 | 13/29 | 8/24 | 15/30 |
| Paired EN | 94/100 | 6/100 | 0/100 | 215/392 | 141/392 | 36/392 | 0/196 | 60/100 | 57/99 | 32/66 | 57/100 |
| Paired AR | 90/100 | 10/100 | 0/100 | 167/392 | 212/392 | 13/392 | 0/184 | 46/100 | 46/99 | 23/66 | 46/100 |

| Pool | Group | Review applicants | Open pairs | Unresolved rules | Rules/person | Aliases | Unknowns routed |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Primary structured | All | 89/100 | 606/2000 | 700/5600 | 7.000 | 46/46 | 29/29 |
| Primary structured | English | 35/40 | 255/800 | 300/2240 | 7.500 | 9/9 | 13/13 |
| Primary structured | Arabic | 25/30 | 162/600 | 184/1680 | 6.133 | 27/27 | 0/0 |
| Primary structured | Bilingual | 29/30 | 189/600 | 216/1680 | 7.200 | 10/10 | 16/16 |
| Primary documents | All | 81/91 | 527/1820 | 605/5096 | 6.648 | 40/40 | 21/21 |
| Primary documents | English | 33/38 | 215/760 | 249/2128 | 6.553 | 6/6 | 9/9 |
| Primary documents | Arabic | 22/26 | 148/520 | 168/1456 | 6.462 | 24/24 | 0/0 |
| Primary documents | Bilingual | 26/27 | 164/540 | 188/1512 | 6.963 | 10/10 | 12/12 |
| Paired EN structured | All | 89/100 | 606/2000 | 700/5600 | 7.000 | 46/46 | 29/29 |
| Paired AR structured | All | 89/100 | 606/2000 | 700/5600 | 7.000 | 46/46 | 29/29 |
| Paired EN documents | All | 83/94 | 536/1880 | 615/5264 | 6.543 | 40/40 | 21/21 |
| Paired AR documents | All | 81/90 | 527/1800 | 605/5040 | 6.722 | 40/40 | 21/21 |

The [protocol](protocol.md) gives the full denominators and interval methods.
The [control](control-results.json), [candidate](candidate-results.json)
and [paired contrasts](language-comparison.json) include subgroup counts,
intervals, review categories, flags, unassigned causes, deficits and ties.
Interpret these as descriptions of synthetic cases. The confidence limits
cannot account for all template, role and seat dependencies.
