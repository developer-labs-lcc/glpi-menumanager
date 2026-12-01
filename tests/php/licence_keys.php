<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-11-04
 */

// Fixed licence keys for the tests (LayoutTest, FuzzUnitTest, GlpiTest, the UI test), all of the
// format 6 (LicenceKey::VERSION) unless named otherwise. The plugin cannot make keys (only Developer
// Labs can, on its website: inc/licence-key.php there, with its secret signing key), so these were
// made once with the website and pasted here, each with the values it was made for (the reserve is 0
// in all keys of MM_TEST_KEYS). The tests never need the website.

/**
 * Valid keys: key => [licensee, last valid day, serial, users (0 = any number)]. The serial is the
 * random number in each key (what LicenceKey::verify() returns as "serial"; without meaning).
 *
 * @var array<string, array{0: string, 1: string, 2: int, 3: int}>
 */
const MM_TEST_KEYS = [
    // Far in the future (the largest day), any number of users – the key stored in GlpiTest
    'FZZZ2-222MG-TAKPN-YWFS5-UC3UT-TDX3H-4N9UK-CRJ7F-WNHFK-8YED8-V6H3R-36XYF-R6ZMP-6G3SP-3GV2U-SDLHZ-PBLWP-7H5BV-VUV5B-TBUS7-PWNFT-3KFSC-VHRH2-9QT8W-3DAFU' => ['Example Corp.', '2205-06-07', 1306084459, 0],
    // For 1 user (GlpiTest: "exceeded")
    'FZZZ2-22498-GZZLP-7T3AV-T67RW-38PZB-Z8L92-LS9XZ-NMV9U-FMBAA-K67ZT-ZQB94-FA58X-YY2BL-HBFRZ-ERN55-67WHA-TCYC6-ADQVP-JAUSP-C7VP4-MVR5F-FGAN2-YZ4Z8-4TF6D' => ['Example Corp.', '2205-06-07', 483327973, 1],
    // Expired: its last day was the first possible one
    'E2222-222HB-B8864-ZKJLD-CPLA5-ZPTEE-8SCUQ-DBSM7-SJWXM-6YN8U-T84YG-9F644-NRYQT-6AV7N-HHSGU-5ATZ9-XLQ82-5REFA-MQ6NJ-MTMSC-KXNUS-NS4J5-Z9LT2-AS4VC-4L3QP' => ['Example Corp.', '2026-01-01', 1026109832, 0],
    // Umlauts in the name, 25 users
    'E2QT2-23MDM-E2TLN-N6NVG-XQF5E-G3JZE-PUY4F-6M8CK-RX8TQ-86QSN-A7FSH-S34LB-QT2PG-VEYCK-GJ7PC-4WJCQ-A6HEU-6C3WV-98K5G-GHWAJ-LV4FK-B4K9S-2KJV6-7ZTPW-4EJRL' => ['Müller & Söhne GmbH', '2027-12-31', 2926315109, 25],
    // The smallest values: first day, one character of name
    'E2222-222QL-6B9TP-Q8HC9-ETHZD-VLRW5-K9GXV-4DFR7-4B738-MGQ5J-R9GJJ-96CZ7-SKQSL-4C3GA-FJ79J-BCUEZ-CZHDD-AFP5L-KPDXZ-JM8ZM-PXX6Q-T2E4W-FYTJ8-PG8TA-4VGNA' => ['A', '2026-01-01', 1514424819, 0],
    // The largest values: last day, users and the longest name (100 characters)
    'FZZZ2-9ZY6Q-A9KYY-KENC9-LXH3T-KWBYR-CW7D3-KCUQJ-7VLCE-DATS3-7EBLK-U3KJX-GW6TT-84GC8-79CQX-B6PRG-3U5Z2-WJXHH-6FP74-NJ5T3-3R3E3-JUM2X-9XVZJ-DNQBJ-3ZLPB' => [
        'ÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄÄ',
        '2205-06-07', 315112573, 4095,
    ],
    // A leap day, 1 user
    'E2SP2-225LA-Z8LR6-289FF-6DJ8Q-HY5CS-GPCYG-KV5UH-NJPW4-PWWMN-A79QC-SB5RQ-HQ3SQ-N4XUP-ENEVE-8URVD-7BHRX-J6RU5-FQG2X-JGVRZ-R4Y3V-5SYW9-8B5GR-RYQBG-58V3Z' => ['Example Corp.', '2028-02-29', 3374265518, 1],
    'E3MS2-23M93-UPDJS-6DBZA-RUKEE-ARYXD-35WQG-TZLLU-T48SR-EAN2M-AG8ZD-ZHCWC-D3Y5S-ZJFQT-KRYSE-U76SV-GDSL7-M7PAG-CW6S5-8U3YU-VS6PB-CVNWY-S9HDL-7CMSL-2M32F' => ['Example Corp.', '2030-07-15', 2621090529, 25],
    // The key of the fuzz tests
    'EUEM2-222G7-9WBNH-8Q7X9-Q9ZGU-BVEMS-EWG6F-5VJPT-X5V2C-PSBAA-YZRKA-V27T8-8RD9L-S3VND-2JA7G-QT3LL-V2BUX-PV7PP-MVHDU-H9Q6D-DR9Z9-GWXT5-837M8-JWNJL-4HKLW' => ['Fuzz Test Ltd', '2099-12-31', 950526568, 0],
    // A second key of the same licence as the first one (another random serial): also valid
    'FZZZ2-223UF-RTS9M-AJKS2-8CFA3-SB7DU-KANU5-F8X4G-Q349T-ZM4Q3-MB9KT-6WK44-FUH5C-G5524-J5XN6-6TQSA-JJPWF-BY24K-KPZMA-676D3-DQFSN-9T6AJ-VUGTA-5JR2U-3SDCX' => ['Example Corp.', '2205-06-07', 3921137167, 0],
];

/** The key stored in GlpiTest and tried in the UI test (Example Corp., until 2205-06-07, any number of users). */
const MM_TEST_KEY = 'FZZZ2-222MG-TAKPN-YWFS5-UC3UT-TDX3H-4N9UK-CRJ7F-WNHFK-8YED8-V6H3R-36XYF-R6ZMP-6G3SP-3GV2U-SDLHZ-PBLWP-7H5BV-VUV5B-TBUS7-PWNFT-3KFSC-VHRH2-9QT8W-3DAFU';

/** For 1 user (Example Corp., until 2205-06-07). */
const MM_TEST_KEY_ONE_USER = 'FZZZ2-22498-GZZLP-7T3AV-T67RW-38PZB-Z8L92-LS9XZ-NMV9U-FMBAA-K67ZT-ZQB94-FA58X-YY2BL-HBFRZ-ERN55-67WHA-TCYC6-ADQVP-JAUSP-C7VP4-MVR5F-FGAN2-YZ4Z8-4TF6D';

/** Expired (Example Corp., until 2026-01-01). */
const MM_TEST_KEY_EXPIRED = 'E2222-222HB-B8864-ZKJLD-CPLA5-ZPTEE-8SCUQ-DBSM7-SJWXM-6YN8U-T84YG-9F644-NRYQT-6AV7N-HHSGU-5ATZ9-XLQ82-5REFA-MQ6NJ-MTMSC-KXNUS-NS4J5-Z9LT2-AS4VC-4L3QP';

/** Müller & Söhne GmbH, until 2027-12-31, 25 users. */
const MM_TEST_KEY_UMLAUT = 'E2QT2-23MDM-E2TLN-N6NVG-XQF5E-G3JZE-PUY4F-6M8CK-RX8TQ-86QSN-A7FSH-S34LB-QT2PG-VEYCK-GJ7PC-4WJCQ-A6HEU-6C3WV-98K5G-GHWAJ-LV4FK-B4K9S-2KJV6-7ZTPW-4EJRL';

/** The key of the fuzz tests (Fuzz Test Ltd, until 2099-12-31, any number of users). */
const MM_TEST_KEY_FUZZ = 'EUEM2-222G7-9WBNH-8Q7X9-Q9ZGU-BVEMS-EWG6F-5VJPT-X5V2C-PSBAA-YZRKA-V27T8-8RD9L-S3VND-2JA7G-QT3LL-V2BUX-PV7PP-MVHDU-H9Q6D-DR9Z9-GWXT5-837M8-JWNJL-4HKLW';

/** The licensee of MM_TEST_KEY and the other keys of Example Corp. */
const MM_TEST_NAME = 'Example Corp.';

/**
 * Keys of 125 characters, signed and with right checks, but with another version number (5 and the
 * later 7; Example Corp., until 2205-06-07): refused as "version". Built bit by bit with the functions
 * of the website.
 */
const MM_TEST_KEY_V5 = 'DZZZ2-2228B-5S9HB-RSG4E-HVBSJ-6K4CZ-Z5YJT-HGG8A-Z6PZE-52JT2-W7T8Q-35AH3-A9WX7-2M3B5-R772U-JSTHZ-QPPSS-PTNLL-YB4K8-HUNPH-YMP8Y-L6AA7-9VSTF-SJYBJ-2Y48Q';
const MM_TEST_KEY_V7 = 'HZZZ2-2237L-8GVEY-K3AK6-8AJ3Y-3Y5TL-9GJ8E-GFA27-FNX34-QYQWN-69SBM-M6AX8-6BJ9H-YWNTD-LAHX3-7QG9J-JTA63-Y5XE5-SF96S-ZC2R6-4LTKN-EZ9QL-6SXYP-KW2ZA-4WNUS';

/**
 * A real key of the earlier format 5 (25 characters, checksums with a secret that was part of the
 * plugin; Example Corp., until 2205-06-07 – the former MM_TEST_KEY): no longer valid, refused as
 * "format".
 */
const MM_TEST_KEY_FORMAT5 = 'FU83T-KYDJS-398RP-V7F89-Y8867';

/**
 * A key with right checks against typing errors and of the name, but signed with another (made-up)
 * signing key instead of the one of Developer Labs (Example Corp., until 2205-06-07): what somebody
 * would get who rebuilt the format without the secret key – refused as "checksum".
 */
const MM_TEST_KEY_FORGED = 'FZZZ2-22222-2222X-7CZ99-7ZFE7-SX3TC-74LMM-8TDCL-HJXDS-UB75Y-6B3NQ-VBLGL-YXGKY-QYJM8-26JG8-WLTXH-JXNAE-FTEXS-49PDL-VJY95-ATFCS-MZUSP-DHS48-L3H68-49MEM';

/**
 * A key of format 6 with the reserve 127 (all 7 bits set; Example Corp., until 2205-06-07, any number
 * of users; serial 776206035): valid, the reserve is only returned. The website never makes such a
 * key yet; this one was built bit by bit with its functions and signed with its key.
 */
const MM_TEST_KEY_RESERVE = 'FZZZZ-S22DL-5YVBK-R2FFH-3SABB-NSU9Q-79TGH-Q3KV6-S33LU-ZXMWB-NECNZ-E2MLD-UVBBS-G8Z7C-W4B96-Z4GH7-AXCQ6-DFQ2Q-8CGZV-2DLSE-YLEJ8-GVNGT-B4W4E-M2WWL-4YDY7';
