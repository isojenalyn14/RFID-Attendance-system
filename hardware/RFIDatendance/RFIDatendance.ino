/*
  ============================================================================
   RFID ATTENDANCE SYSTEM  -  Arduino Uno (ATmega328P) + RC522 (Serial Monitor)
  ============================================================================

  HARDWARE
  - Arduino Uno
  - RC522 RFID reader module (3.3 V ONLY - never power it from 5 V)
  - No LCD needed: everything is shown in the Serial Monitor (9600 baud)
    and can be saved to a CSV file with attendance_logger.ps1

  RC522 WIRING
     RC522 SDA/SS  -> D10
     RC522 SCK     -> D13
     RC522 MOSI    -> D11
     RC522 MISO    -> D12
     RC522 RST     -> D9
     RC522 VCC     -> 3.3V
     RC522 GND     -> GND
     RC522 IRQ     -> not connected

  WHAT IT DOES
  - Reads MIFARE cards / fobs with the RC522 RFID reader (SPI)
  - Toggles each student between TIME IN and TIME OUT on every scan
    (saved in EEPROM, so it is not lost when the power goes off)
  - Prints CARD,<UID> on every tap for the website's RFID Scan Station page
    (public/station.html, which sends it to the website's attendance API).
  - Prints local attendance records to the Serial Monitor:
        ATTENDANCE,<UID>,<Name>,<IN or OUT>,<YYYY-MM-DD HH:MM:SS>
  - Stores the student roster in EEPROM (up to 20 students, names up to 16 chars)
  - Lets you enroll / remove / list students from the Serial Monitor
  - Keeps a small software clock (set it with SETTIME, or let the included
    attendance_logger.ps1 sync it from the PC automatically)

  ----------------------------------------------------------------------------
  SERIAL MONITOR COMMANDS (9600 baud, "New Line" or "Both NL & CR")
  ----------------------------------------------------------------------------
     HELP                          show all commands
     ENROLL                        enroll cards by scanning (then type the name)
     ADD <UID> <Full Name>         add a card directly, e.g. ADD A1B2C3D4 Juan Dela Cruz
     REMOVE <UID>                  remove a card
     LIST                          show all students and IN/OUT status
     NEWDAY                        reset everyone to OUT for a new day
     CLEAR YES                     remove all students
     SETTIME YYYY-MM-DD HH:MM:SS   set the software clock
     TIME                          show the clock
     STATUS                        reader / roster / clock status
     CANCEL                        leave enroll mode

  TYPICAL ENROLL FLOW (no LCD needed)
     1. Open Serial Monitor at 9600 baud.
     2. Type ENROLL and press Enter (or just tap an unknown card and copy the
        ADD command that is printed).
     3. Tap the new card on the reader -> "New card UID: XXXX" is printed.
     4. Type the student's full name and press Enter.
     5. Tap the next card, etc. Type CANCEL when finished.

  TAKING ATTENDANCE
     Just tap the card. The Serial Monitor prints:
        # TIME IN  -> Juan Dela Cruz  |  IN  08:12:33
        ATTENDANCE,A1B2C3D4,Juan Dela Cruz,IN,2026-12-17 08:12:33
     Tap again -> TIME OUT. Run NEWDAY each morning to reset everyone to OUT.

  REQUIRED LIBRARY (already installed on this PC)
     - MFRC522 by GithubCommunity (1.4.12)
  ============================================================================
*/

// ============================ SETTINGS =====================================
const uint8_t SS_PIN  = 10;    // RC522 SDA/SS
const uint8_t RST_PIN = 9;     // RC522 RST

const unsigned long SERIAL_BAUD      = 9600;
const uint8_t       MAX_STUDENTS     = 20;    // max 20 students in EEPROM
const uint8_t       NAME_LEN         = 16;    // max name length
const uint8_t       UID_MAX          = 7;     // supports 4-byte and 7-byte UIDs
const unsigned long READER_RETRY_MS  = 2000;  // retry period when RC522 is missing
const unsigned long READER_REARM_MS  = 5000;  // quiet re-init while no card is seen (recovers weak-power clones)
const unsigned long CARD_COOLDOWN_MS = 3500;  // ignore same card re-triggered too fast
const uint8_t       CMD_BUF_SIZE     = 72;

// EEPROM layout: [0]='R' [1]='F' [2]=version [3]=count, then Student records
const uint8_t       EEPROM_VERSION   = 1;
const int           EEPROM_BASE      = 4;

// ============================ LIBRARIES ====================================
#include <SPI.h>
#include <MFRC522.h>
#include <EEPROM.h>
#include <stddef.h>

// ============================ DATA ==========================================
struct Student {
  uint8_t uidLen;
  uint8_t uid[UID_MAX];
  char    name[NAME_LEN + 1];
  uint8_t inState;             // 0 = currently OUT (next scan = IN), 1 = currently IN
};

Student students[MAX_STUDENTS];
uint8_t studentCount = 0;

MFRC522 rfid(SS_PIN, RST_PIN);
bool    readerReady = false;
uint8_t readerVersion = 0;
unsigned long lastReaderRetryMs = 0;
unsigned long lastActivityMs = 0;   // last time a card was seen or the reader was re-armed

// card cooldown (prevents one tap from being counted twice)
uint8_t  lastCardUid[UID_MAX];
uint8_t  lastCardLen = 0;
bool     lastCardValid = false;
unsigned long lastCardMs = 0;

// serial command buffer
char    cmdBuf[CMD_BUF_SIZE];
uint8_t cmdLen = 0;
bool    cmdOverflow = false;

// enroll mode
bool    enrollWaitingForCard = false;
bool    enrollWaitingForName = false;
uint8_t pendingUid[UID_MAX];
uint8_t pendingUidLen = 0;

// software clock (no RTC module needed)
bool     clockSet = false;
uint16_t nowYear = 2026;
uint8_t  nowMonth = 1, nowDay = 1;
uint8_t  nowHour = 0, nowMin = 0, nowSec = 0;
unsigned long clockTickMs = 0;

// ============================ SMALL HELPERS ================================
bool equalsIgnoreCase(const char* a, const char* b) {
  while (*a && *b) {
    char ca = *a++;
    char cb = *b++;
    if (ca >= 'a' && ca <= 'z') ca -= 32;
    if (cb >= 'a' && cb <= 'z') cb -= 32;
    if (ca != cb) return false;
  }
  return (*a == '\0' && *b == '\0');
}

int hexNibble(char c) {
  if (c >= '0' && c <= '9') return c - '0';
  if (c >= 'A' && c <= 'F') return c - 'A' + 10;
  if (c >= 'a' && c <= 'f') return c - 'a' + 10;
  return -1;
}

// UID bytes -> uppercase hex string (out must hold at least 2*len+1 chars)
void uidToHex(const uint8_t* uid, uint8_t len, char* out) {
  static const char hexChars[] = "0123456789ABCDEF";
  for (uint8_t i = 0; i < len; i++) {
    out[i * 2]     = hexChars[uid[i] >> 4];
    out[i * 2 + 1] = hexChars[uid[i] & 0x0F];
  }
  out[len * 2] = '\0';
}

// "A1B2C3D4" -> bytes. Accepts 2..14 hex digits (even count). No spaces.
bool parseUid(const char* s, uint8_t* uid, uint8_t& len) {
  size_t n = strlen(s);
  if (n < 2 || (n % 2) != 0 || n > (size_t)(UID_MAX * 2)) return false;
  for (size_t i = 0; i < n; i += 2) {
    int hi = hexNibble(s[i]);
    int lo = hexNibble(s[i + 1]);
    if (hi < 0 || lo < 0) return false;
    uid[i / 2] = (uint8_t)((hi << 4) | lo);
  }
  len = (uint8_t)(n / 2);
  return true;
}

// Keep names safe for serial/CSV: ASCII printable only, no commas, max 16 chars
void cleanName(const char* in, char* out) {
  uint8_t j = 0;
  bool lastWasSpace = true;
  for (const char* p = in; *p && j < NAME_LEN; p++) {
    char c = *p;
    if (c == ',') c = ' ';
    if (c < 32 || c > 126) continue;
    if (c == ' ') {
      if (lastWasSpace) continue;
      lastWasSpace = true;
    } else {
      lastWasSpace = false;
    }
    out[j++] = c;
  }
  while (j > 0 && out[j - 1] == ' ') j--;
  out[j] = '\0';
}

void printHexByte(uint8_t v) {
  if (v < 0x10) Serial.print('0');
  Serial.print(v, HEX);
}

void printStatus(MFRC522::StatusCode s) {
  Serial.print((int)s);
  Serial.print(' ');
  switch (s) {
    case MFRC522::STATUS_OK:              Serial.print(F("OK")); break;
    case MFRC522::STATUS_ERROR:           Serial.print(F("ERROR")); break;
    case MFRC522::STATUS_COLLISION:       Serial.print(F("COLLISION")); break;
    case MFRC522::STATUS_TIMEOUT:         Serial.print(F("TIMEOUT")); break;
    case MFRC522::STATUS_NO_ROOM:         Serial.print(F("NO_ROOM")); break;
    case MFRC522::STATUS_INTERNAL_ERROR:  Serial.print(F("INTERNAL_ERROR")); break;
    case MFRC522::STATUS_INVALID:         Serial.print(F("INVALID")); break;
    case MFRC522::STATUS_CRC_WRONG:       Serial.print(F("CRC_WRONG")); break;
    case MFRC522::STATUS_MIFARE_NACK:     Serial.print(F("MIFARE_NACK")); break;
    default:                              Serial.print(F("UNKNOWN")); break;
  }
}

// ============================ SOFTWARE CLOCK ===============================
uint8_t daysInMonth(uint16_t y, uint8_t m) {
  static const uint8_t dm[12] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
  if (m == 2) {
    bool leap = ((y % 4 == 0) && ((y % 100 != 0) || (y % 400 == 0)));
    return leap ? 29 : 28;
  }
  return dm[m - 1];
}

void clockTick() {
  if (!clockSet) return;
  unsigned long now = millis();
  unsigned long elapsed = (now - clockTickMs) / 1000UL;
  if (elapsed == 0) return;
  clockTickMs += elapsed * 1000UL;
  while (elapsed > 0) {
    elapsed--;
    nowSec++;
    if (nowSec >= 60) {
      nowSec = 0;
      nowMin++;
      if (nowMin >= 60) {
        nowMin = 0;
        nowHour++;
        if (nowHour >= 24) {
          nowHour = 0;
          uint8_t dim = daysInMonth(nowYear, nowMonth);
          nowDay++;
          if (nowDay > dim) {
            nowDay = 1;
            nowMonth++;
            if (nowMonth > 12) {
              nowMonth = 1;
              nowYear++;
            }
          }
        }
      }
    }
  }
}

void formatDateTime(char* out, size_t n) {
  if (!clockSet) {
    snprintf(out, n, "0000-00-00 00:00:00");
    return;
  }
  snprintf(out, n, "%04u-%02u-%02u %02u:%02u:%02u",
           (unsigned int)nowYear, (unsigned int)nowMonth, (unsigned int)nowDay,
           (unsigned int)nowHour, (unsigned int)nowMin, (unsigned int)nowSec);
}

void formatTime(char* out, size_t n) {
  if (!clockSet) {
    snprintf(out, n, "--:--:--");
    return;
  }
  snprintf(out, n, "%02u:%02u:%02u",
           (unsigned int)nowHour, (unsigned int)nowMin, (unsigned int)nowSec);
}

// "YYYY-MM-DD HH:MM:SS" -> sets the clock. Returns false if the text is invalid.
bool setClockFromString(const char* s) {
  unsigned int y = 0, mo = 0, d = 0, h = 0, mi = 0, se = 0;
  int used = 0;
  if (sscanf(s, "%u-%u-%u %u:%u:%u%n", &y, &mo, &d, &h, &mi, &se, &used) != 6) return false;
  const char* tail = s + used;
  while (*tail == ' ' || *tail == '\t') tail++;
  if (*tail != '\0') return false;
  if (y < 2000 || y > 2099) return false;
  if (mo < 1 || mo > 12) return false;
  if (d < 1 || d > daysInMonth((uint16_t)y, (uint8_t)mo)) return false;
  if (h > 23 || mi > 59 || se > 59) return false;
  nowYear = (uint16_t)y;
  nowMonth = (uint8_t)mo;
  nowDay = (uint8_t)d;
  nowHour = (uint8_t)h;
  nowMin = (uint8_t)mi;
  nowSec = (uint8_t)se;
  clockTickMs = millis();
  clockSet = true;
  return true;
}

// ============================ EEPROM ROSTER ================================
void initRoster() {
  studentCount = 0;
  EEPROM.update(0, (uint8_t)'R');
  EEPROM.update(1, (uint8_t)'F');
  EEPROM.update(2, EEPROM_VERSION);
  EEPROM.update(3, (uint8_t)0);
}

void saveHeader() {
  EEPROM.update(3, studentCount);
}

void saveStudent(uint8_t idx) {
  EEPROM.put(EEPROM_BASE + (int)idx * (int)sizeof(Student), students[idx]);
}

void saveInState(uint8_t idx) {
  int addr = EEPROM_BASE + (int)idx * (int)sizeof(Student) + (int)offsetof(Student, inState);
  EEPROM.update(addr, students[idx].inState);
}

void eraseRoster() {
  studentCount = 0;
  saveHeader();
}

void loadRoster() {
  if (EEPROM.read(0) != 'R' || EEPROM.read(1) != 'F' || EEPROM.read(2) != EEPROM_VERSION) {
    initRoster();
    return;
  }
  uint8_t cnt = EEPROM.read(3);
  if (cnt > MAX_STUDENTS) {
    initRoster();
    return;
  }
  studentCount = cnt;
  for (uint8_t i = 0; i < studentCount; i++) {
    Student s;
    EEPROM.get(EEPROM_BASE + (int)i * (int)sizeof(Student), s);
    if (s.uidLen == 0 || s.uidLen > UID_MAX || s.inState > 1) {
      studentCount = i;
      saveHeader();
      break;
    }
    s.name[NAME_LEN] = '\0';
    students[i] = s;
  }
}

int findStudent(const uint8_t* uid, uint8_t len) {
  for (uint8_t i = 0; i < studentCount; i++) {
    if (students[i].uidLen == len && memcmp(students[i].uid, uid, len) == 0) return (int)i;
  }
  return -1;
}

// Adds a new student. Returns index (0..MAX-1) or -1 when the roster is full.
int addStudent(const uint8_t* uid, uint8_t uidLen, const char* name) {
  if (studentCount >= MAX_STUDENTS) return -1;
  uint8_t idx = studentCount++;
  students[idx].uidLen = uidLen;
  memset(students[idx].uid, 0, UID_MAX);
  memcpy(students[idx].uid, uid, uidLen);
  strncpy(students[idx].name, name, NAME_LEN);
  students[idx].name[NAME_LEN] = '\0';
  students[idx].inState = 0;
  saveStudent(idx);
  saveHeader();
  return (int)idx;
}

void removeStudentAt(uint8_t idx) {
  for (uint8_t i = idx; i + 1 < studentCount; i++) {
    students[i] = students[i + 1];
  }
  studentCount--;
  saveHeader();
  for (uint8_t i = idx; i < studentCount; i++) {
    saveStudent(i);
  }
}

// ============================ RC522 READER =================================
bool initReader(bool verbose) {
  rfid.PCD_Init();
  delay(50);                       // let the RC522 oscillator settle
  uint8_t v = rfid.PCD_ReadRegister(MFRC522::VersionReg);
  readerVersion = v;

  if (v == 0x00 || v == 0xFF) {
    readerReady = false;
    if (verbose) {
      Serial.println(F("RC522 NOT FOUND - check 3.3V power and SPI wiring:"));
      Serial.println(F("   SDA/SS=D10  SCK=D13  MOSI=D11  MISO=D12  RST=D9  VCC=3.3V  GND=GND"));
    }
    return false;
  }

  readerReady = true;
  rfid.PCD_AntennaOn();                           // make sure TX1/TX2 drivers are enabled
  rfid.PCD_SetAntennaGain(MFRC522::RxGain_max);   // best read range with small antennas
  delay(5);
  if (verbose) {
    Serial.print(F("RC522 detected - version register 0x"));
    if (v < 0x10) Serial.print('0');
    Serial.print(v, HEX);
    if (v == 0x91 || v == 0x92) {
      Serial.println(F(" (genuine MFRC522) - OK"));
    } else if (v == 0x88) {
      Serial.println(F(" (clone chip) - OK, reads may be less reliable"));
    } else if (v == 0x12 || v == 0x18) {
      Serial.println(F(" (clone/unknown version) - trying anyway; if cards never read,"));
      Serial.println(F("   check the 3.3V power and SPI wiring/soldering."));
    } else {
      Serial.println(F(" (unknown version) - proceeding anyway"));
    }
  }
  return true;
}

// Quietly re-initialises the RC522. Some clone boards / weak 3.3 V supplies reset
// or stop radiating when the antenna switches on, so re-arm when no card is around.
void rearmReader() {
  rfid.PCD_StopCrypto1();
  rfid.PCD_Init();
  delay(10);
  rfid.PCD_AntennaOn();
  rfid.PCD_SetAntennaGain(MFRC522::RxGain_max);
}

// Used by DIAG: select the card that just answered and print its UID once.
bool diagReportCard(bool& gotUid) {
  if (rfid.PICC_Select(&rfid.uid) != MFRC522::STATUS_OK) return false;
  if (!gotUid) {
    char h[UID_MAX * 2 + 1];
    uint8_t l = rfid.uid.size;
    if (l > UID_MAX) l = UID_MAX;
    uidToHex(rfid.uid.uidByte, l, h);
    Serial.print(F("  CARD DETECTED! UID="));
    Serial.print(h);
    Serial.print(F(" SAK=0x"));
    printHexByte(rfid.uid.sak);
    Serial.println();
    gotUid = true;
  }
  rfid.PICC_HaltA();
  rfid.PCD_StopCrypto1();
  return true;
}

// DIAG command: prints chip registers and polls cards for 8 seconds, counting
// every response so we can tell "no card reply" from "reader not responding".
void runDiag() {
  Serial.println();
  Serial.println(F("===== DIAG: RC522 reader test ====="));
  if (!readerReady) initReader(false);

  Serial.print(F("VersionReg=0x"));    printHexByte(rfid.PCD_ReadRegister(MFRC522::VersionReg));
  Serial.print(F("  TxControlReg=0x")); printHexByte(rfid.PCD_ReadRegister(MFRC522::TxControlReg));
  Serial.print(F("  RFCfgReg=0x"));    printHexByte(rfid.PCD_ReadRegister(MFRC522::RFCfgReg));
  Serial.print(F("  TxASKReg=0x"));    printHexByte(rfid.PCD_ReadRegister(MFRC522::TxASKReg));
  Serial.print(F("  ModWidthReg=0x")); printHexByte(rfid.PCD_ReadRegister(MFRC522::ModWidthReg));
  Serial.println();
  Serial.print(F("CommandReg=0x"));    printHexByte(rfid.PCD_ReadRegister(MFRC522::CommandReg));
  Serial.print(F("  ErrorReg=0x"));    printHexByte(rfid.PCD_ReadRegister(MFRC522::ErrorReg));
  Serial.print(F("  CollReg=0x"));     printHexByte(rfid.PCD_ReadRegister(MFRC522::CollReg));
  Serial.print(F("  Status2Reg=0x"));  printHexByte(rfid.PCD_ReadRegister(MFRC522::Status2Reg));
  Serial.println();
  Serial.println(F("Hold the card FLAT on the center of the antenna for 8 seconds..."));
  Serial.println(F("(move it slowly over the coil while the test runs)"));

  unsigned long start = millis();
  uint16_t reqaOk = 0, reqaTimeout = 0, reqaOther = 0;
  uint16_t wupaOk = 0, wupaTimeout = 0, wupaOther = 0;
  bool gotUid = false;
  bool firstOtherPrinted = false;

  while (millis() - start < 8000UL) {
    byte atqa[2];
    byte len = 2;

    // --- REQA poll ---
    MFRC522::StatusCode st = rfid.PICC_RequestA(atqa, &len);
    if (st == MFRC522::STATUS_OK) {
      reqaOk++;
      if (reqaOk == 1) {
        Serial.print(F("  REQA reply! ATQA=0x"));
        printHexByte(atqa[0]);
        printHexByte(atqa[1]);
        Serial.println();
      }
      diagReportCard(gotUid);
    } else if (st == MFRC522::STATUS_TIMEOUT) {
      reqaTimeout++;
    } else {
      if (!firstOtherPrinted) {
        firstOtherPrinted = true;
        Serial.print(F("  REQA status: "));
        printStatus(st);
        Serial.println();
      }
      reqaOther++;
    }

    // --- WUPA poll (also wakes cards that are in HALT state) ---
    len = 2;
    MFRC522::StatusCode st2 = rfid.PICC_WakeupA(atqa, &len);
    if (st2 == MFRC522::STATUS_OK) {
      wupaOk++;
      if (wupaOk == 1) {
        Serial.print(F("  WUPA reply! ATQA=0x"));
        printHexByte(atqa[0]);
        printHexByte(atqa[1]);
        Serial.println();
      }
      diagReportCard(gotUid);
    } else if (st2 == MFRC522::STATUS_TIMEOUT) {
      wupaTimeout++;
    } else {
      wupaOther++;
    }
  }

  Serial.print(F("DIAG REQA: ok=")); Serial.print(reqaOk);
  Serial.print(F(" timeout=")); Serial.print(reqaTimeout);
  Serial.print(F(" other=")); Serial.println(reqaOther);
  Serial.print(F("DIAG WUPA: ok=")); Serial.print(wupaOk);
  Serial.print(F(" timeout=")); Serial.print(wupaTimeout);
  Serial.print(F(" other=")); Serial.println(wupaOther);

  if (gotUid) {
    Serial.println(F("=> RESULT: the reader CAN read the card. Normal scanning resumed."));
  } else if (reqaOk > 0 || wupaOk > 0) {
    Serial.println(F("=> RESULT: card answered, but UID could not be read (weak signal)."));
    Serial.println(F("   Hold the card closer/flatter on the antenna center, check 3.3V power,"));
    Serial.println(F("   then run DIAG again."));
  } else {
    Serial.println(F("=> RESULT: NO card response at all. SPI to the RC522 works, but no 13.56MHz field/card reply."));
    Serial.println(F("   1) POWER: add a 100uF capacitor between 3V3 and GND right at the RC522, keep"));
    Serial.println(F("      wires short and firm, or use a separate 3.3V supply (share GND with the Uno)."));
    Serial.println(F("   2) CARD: use a 13.56MHz MIFARE Classic card/fob (not 125kHz), flat on the coil."));
    Serial.println(F("   3) If it still never answers, the RC522 module (clone 0x18 chip) is likely faulty."));
  }

  // restore a clean reader state for normal attendance scanning
  rfid.PCD_Init();
  delay(20);
  rfid.PCD_AntennaOn();
  rfid.PCD_SetAntennaGain(MFRC522::RxGain_max);
  lastActivityMs = millis();
  Serial.println(F("Normal scanning resumed."));
  Serial.println();
}

// ============================ SCAN HANDLING ================================
void processCard(const uint8_t* uid, uint8_t uidLen, const char* uidHex) {
  // Machine-readable line for the website's "RFID Scan Station" page (public/station.html).
  // Printed on every detected card, whether or not it is in the local roster.
  Serial.print(F("CARD,"));
  Serial.println(uidHex);

  if (enrollWaitingForName) {
    Serial.println(F("(Type the student's name or CANCEL in the Serial Monitor first.)"));
    return;
  }

  // ---- Enroll mode: scanned card becomes a new student ----
  if (enrollWaitingForCard) {
    int existing = findStudent(uid, uidLen);
    if (existing >= 0) {
      Serial.print(F("Card is already enrolled as: "));
      Serial.println(students[existing].name);
      Serial.println(F("Scan another card, or type CANCEL to finish."));
      return;
    }
    memcpy(pendingUid, uid, uidLen);
    pendingUidLen = uidLen;
    enrollWaitingForCard = false;
    enrollWaitingForName = true;
    Serial.print(F("New card UID: "));
    Serial.println(uidHex);
    Serial.println(F("Type the student's full name and press Enter (or CANCEL):"));
    return;
  }

  // ---- Normal attendance scan ----
  int idx = findStudent(uid, uidLen);
  if (idx < 0) {
    Serial.println();
    Serial.print(F("UNKNOWN,"));
    Serial.println(uidHex);
    Serial.println(F("# This card is NOT enrolled yet."));
    Serial.print(F("# To enroll it: type  ENROLL  and scan it,  or type:  ADD "));
    Serial.print(uidHex);
    Serial.println(F(" <Full Name>"));
    return;
  }

  bool isIn = (students[idx].inState == 0);
  students[idx].inState = isIn ? 1 : 0;
  saveInState((uint8_t)idx);

  char dt[24];
  char tm[12];
  formatDateTime(dt, sizeof(dt));
  formatTime(tm, sizeof(tm));

  char label[8];
  snprintf(label, sizeof(label), "%s %s", isIn ? "IN " : "OUT", tm);

  Serial.println();
  Serial.print(F("# "));
  Serial.print(isIn ? F("TIME IN  -> ") : F("TIME OUT -> "));
  Serial.print(students[idx].name);
  Serial.print(F("  |  "));
  Serial.println(label);

  Serial.print(F("ATTENDANCE,"));
  Serial.print(uidHex);
  Serial.print(',');
  Serial.print(students[idx].name);
  Serial.print(',');
  Serial.print(isIn ? F("IN") : F("OUT"));
  Serial.print(',');
  Serial.println(dt);
}

// ============================ SERIAL COMMANDS ==============================
void printHelp() {
  Serial.println();
  Serial.println(F("Commands:"));
  Serial.println(F("  HELP                          show this help"));
  Serial.println(F("  ENROLL                        enroll cards by scanning, then type the name"));
  Serial.println(F("  ADD <UID> <Full Name>         add or rename a card (e.g. ADD A1B2C3D4 Juan Dela Cruz)"));
  Serial.println(F("  REMOVE <UID>                  remove a card from the roster"));
  Serial.println(F("  LIST                          show all students and their IN/OUT status"));
  Serial.println(F("  NEWDAY                        reset every student to OUT for a new day"));
  Serial.println(F("  CLEAR YES                     remove all students"));
  Serial.println(F("  SETTIME YYYY-MM-DD HH:MM:SS   set the software clock"));
  Serial.println(F("  TIME                          show the clock"));
  Serial.println(F("  STATUS                        reader / roster / clock status"));
  Serial.println(F("  DIAG                          test the reader for 8 s (diagnose card not detected)"));
  Serial.println(F("  CANCEL                        leave enroll mode"));
  Serial.println();
}

void handleCommand(char* line) {
  while (*line == ' ' || *line == '\t') line++;
  int n = (int)strlen(line);
  while (n > 0 && (line[n - 1] == ' ' || line[n - 1] == '\t')) line[--n] = '\0';
  if (line[0] == '\0') return;

  // split first word from the rest of the line
  char* arg = line;
  while (*arg && *arg != ' ' && *arg != '\t') arg++;
  if (*arg) {
    *arg++ = '\0';
    while (*arg == ' ' || *arg == '\t') arg++;
  }

  // ---------------- HELP ----------------
  if (equalsIgnoreCase(line, "HELP")) {
    printHelp();
    return;
  }

  // ---------------- ENROLL ----------------
  if (equalsIgnoreCase(line, "ENROLL")) {
    enrollWaitingForCard = true;
    enrollWaitingForName = false;
    Serial.println(F("Enroll mode ON. Scan the card to add (or type CANCEL to finish)."));
    return;
  }

  // ---------------- CANCEL ----------------
  if (equalsIgnoreCase(line, "CANCEL")) {
    enrollWaitingForCard = false;
    enrollWaitingForName = false;
    Serial.println(F("Enroll mode finished."));
    return;
  }

  // ---------------- ADD <UID> <Name> ----------------
  if (equalsIgnoreCase(line, "ADD")) {
    char* namePtr = arg;
    while (*namePtr && *namePtr != ' ' && *namePtr != '\t') namePtr++;
    if (*namePtr) {
      *namePtr++ = '\0';
      while (*namePtr == ' ' || *namePtr == '\t') namePtr++;
    }
    uint8_t uid[UID_MAX];
    uint8_t uidLen = 0;
    char clean[NAME_LEN + 1];
    cleanName(namePtr, clean);
    if (!parseUid(arg, uid, uidLen) || clean[0] == '\0') {
      Serial.println(F("Usage: ADD <UID> <Full Name>   e.g. ADD A1B2C3D4 Juan Dela Cruz"));
      return;
    }
    char uidHex[UID_MAX * 2 + 1];
    uidToHex(uid, uidLen, uidHex);

    int existing = findStudent(uid, uidLen);
    if (existing >= 0) {
      strncpy(students[existing].name, clean, NAME_LEN);
      students[existing].name[NAME_LEN] = '\0';
      saveStudent((uint8_t)existing);
      Serial.print(F("Updated: "));
      Serial.print(uidHex);
      Serial.print(F(" = "));
      Serial.println(students[existing].name);
      return;
    }
    int idx = addStudent(uid, uidLen, clean);
    if (idx < 0) {
      Serial.print(F("Roster is full ("));
      Serial.print(MAX_STUDENTS);
      Serial.println(F(" students). Remove one first: REMOVE <UID>"));
      return;
    }
    Serial.print(F("Enrolled: "));
    Serial.print(uidHex);
    Serial.print(F(" = "));
    Serial.print(clean);
    Serial.println(F("  (saved in EEPROM)"));
    return;
  }

  // ---------------- REMOVE <UID> ----------------
  if (equalsIgnoreCase(line, "REMOVE")) {
    uint8_t uid[UID_MAX];
    uint8_t uidLen = 0;
    if (!parseUid(arg, uid, uidLen)) {
      Serial.println(F("Usage: REMOVE <UID>   e.g. REMOVE A1B2C3D4"));
      return;
    }
    int idx = findStudent(uid, uidLen);
    if (idx < 0) {
      Serial.println(F("UID not found in the roster."));
      return;
    }
    char uidHex[UID_MAX * 2 + 1];
    uidToHex(uid, uidLen, uidHex);
    char removedName[NAME_LEN + 1];
    strncpy(removedName, students[idx].name, NAME_LEN);
    removedName[NAME_LEN] = '\0';
    removeStudentAt((uint8_t)idx);
    Serial.print(F("Removed: "));
    Serial.print(uidHex);
    Serial.print(F(" - "));
    Serial.println(removedName);
    return;
  }

  // ---------------- LIST ----------------
  if (equalsIgnoreCase(line, "LIST")) {
    Serial.print(F("Roster: "));
    Serial.print(studentCount);
    Serial.print('/');
    Serial.print(MAX_STUDENTS);
    Serial.println(F(" student(s)"));
    if (studentCount == 0) {
      Serial.println(F("  (empty - scan an unknown card or type ENROLL to add one)"));
      return;
    }
    for (uint8_t i = 0; i < studentCount; i++) {
      char uidHex[UID_MAX * 2 + 1];
      uidToHex(students[i].uid, students[i].uidLen, uidHex);
      Serial.print(i + 1);
      Serial.print(F(". "));
      Serial.print(uidHex);
      for (uint8_t k = (uint8_t)strlen(uidHex); k < 14; k++) Serial.print(' ');
      Serial.print(F(" | "));
      Serial.print(students[i].name);
      for (uint8_t k = (uint8_t)strlen(students[i].name); k < NAME_LEN; k++) Serial.print(' ');
      Serial.print(F(" | "));
      Serial.println(students[i].inState ? F("IN  (next scan = OUT)") : F("OUT (next scan = IN)"));
    }
    return;
  }

  // ---------------- NEWDAY ----------------
  if (equalsIgnoreCase(line, "NEWDAY")) {
    for (uint8_t i = 0; i < studentCount; i++) {
      if (students[i].inState != 0) {
        students[i].inState = 0;
        saveInState(i);
      }
    }
    Serial.println(F("New day: every student is OUT again. Next scan of each card = TIME IN."));
    return;
  }

  // ---------------- CLEAR YES ----------------
  if (equalsIgnoreCase(line, "CLEAR")) {
    if (equalsIgnoreCase(arg, "YES")) {
      eraseRoster();
      Serial.println(F("All students removed. The roster is now empty."));
    } else {
      Serial.println(F("WARNING: this removes ALL students from the roster."));
      Serial.println(F("Type:  CLEAR YES"));
    }
    return;
  }

  // ---------------- SETTIME ----------------
  if (equalsIgnoreCase(line, "SETTIME")) {
    if (setClockFromString(arg)) {
      char dt[24];
      formatDateTime(dt, sizeof(dt));
      Serial.print(F("Clock set: "));
      Serial.println(dt);
    } else {
      Serial.println(F("Usage: SETTIME YYYY-MM-DD HH:MM:SS   e.g. SETTIME 2026-12-17 08:30:00"));
    }
    return;
  }

  // ---------------- TIME ----------------
  if (equalsIgnoreCase(line, "TIME")) {
    if (clockSet) {
      char dt[24];
      formatDateTime(dt, sizeof(dt));
      Serial.print(F("Clock: "));
      Serial.println(dt);
    } else {
      Serial.println(F("Clock is not set. Use: SETTIME YYYY-MM-DD HH:MM:SS"));
    }
    return;
  }

  // ---------------- STATUS ----------------
  if (equalsIgnoreCase(line, "STATUS")) {
    Serial.print(F("Reader: "));
    if (readerReady) {
      Serial.print(F("RC522 OK (version register 0x"));
      if (readerVersion < 0x10) Serial.print('0');
      Serial.print(readerVersion, HEX);
      Serial.println(')');
    } else {
      Serial.println(F("RC522 NOT RESPONDING - check 3.3V power and SPI wiring"));
    }
    Serial.print(F("Roster: "));
    Serial.print(studentCount);
    Serial.print('/');
    Serial.print(MAX_STUDENTS);
    Serial.println(F(" student(s)"));
    char dt[24];
    if (clockSet) {
      formatDateTime(dt, sizeof(dt));
      Serial.print(F("Clock: "));
      Serial.println(dt);
    } else {
      Serial.println(F("Clock: not set"));
    }
    return;
  }

  // ---------------- DIAG ----------------
  if (equalsIgnoreCase(line, "DIAG")) {
    runDiag();
    return;
  }

  // ---------------- Unknown ----------------
  Serial.print(F("Unknown command: "));
  Serial.println(line);
  Serial.println(F("Type HELP to see the list of commands."));
}

void processSerialLine(char* line) {
  while (*line == ' ' || *line == '\t') line++;
  int n = (int)strlen(line);
  while (n > 0 && (line[n - 1] == ' ' || line[n - 1] == '\t')) line[--n] = '\0';

  // If we are waiting for the name of a freshly scanned card, this line is the name
  if (enrollWaitingForName) {
    if (equalsIgnoreCase(line, "CANCEL")) {
      enrollWaitingForName = false;
      enrollWaitingForCard = false;
      Serial.println(F("Enrollment cancelled."));
      return;
    }
    char name[NAME_LEN + 1];
    cleanName(line, name);
    if (name[0] == '\0') {
      Serial.println(F("Name cannot be empty. Type the student's name (or CANCEL):"));
      return;                    // stay in "waiting for name"
    }
    int idx = addStudent(pendingUid, pendingUidLen, name);
    char uidHex[UID_MAX * 2 + 1];
    uidToHex(pendingUid, pendingUidLen, uidHex);
    if (idx < 0) {
      Serial.print(F("Roster is full ("));
      Serial.print(MAX_STUDENTS);
      Serial.println(F(" students). Remove one first with: REMOVE <UID>"));
      enrollWaitingForName = false;
      enrollWaitingForCard = false;
      return;
    }
    Serial.print(F("Enrolled: "));
    Serial.print(uidHex);
    Serial.print(F(" = "));
    Serial.print(name);
    Serial.println(F("  (saved in EEPROM)"));
    Serial.println(F("Scan the next card to enroll, or type CANCEL to finish."));
    enrollWaitingForName = false;
    enrollWaitingForCard = true;   // stay in enroll mode for more cards
    return;
  }

  handleCommand(line);
}

void handleSerial() {
  while (Serial.available() > 0) {
    char c = (char)Serial.read();
    if (c == '\r') continue;
    if (c == '\n') {
      if (cmdOverflow) {
        cmdOverflow = false;
        cmdLen = 0;
        Serial.println(F("Line too long - command ignored."));
        continue;
      }
      if (cmdLen == 0) continue;
      cmdBuf[cmdLen] = '\0';
      cmdLen = 0;
      processSerialLine(cmdBuf);
    } else if (cmdLen < CMD_BUF_SIZE - 1) {
      cmdBuf[cmdLen++] = c;
    } else {
      cmdOverflow = true;
    }
  }
}

// ============================ SETUP / LOOP =================================
void setup() {
  Serial.begin(SERIAL_BAUD);

  loadRoster();

  SPI.begin();
  rfid.PCD_Init();
  delay(50);

  Serial.println();
  Serial.println(F("=============================================="));
  Serial.println(F(" RFID ATTENDANCE SYSTEM - Arduino Uno + RC522"));
  Serial.println(F(" Wiring: SS=D10, RST=D9, SCK=D13, MOSI=D11, MISO=D12, 3.3V"));
  Serial.println(F("=============================================="));

  initReader(true);

  Serial.print(F("Students loaded from EEPROM: "));
  Serial.println(studentCount);
  Serial.println(F("Clock not set. Use: SETTIME YYYY-MM-DD HH:MM:SS"));
  Serial.println(F("Type HELP to see the commands."));
  Serial.println();
  Serial.println(F("Tap a card on the reader..."));
  Serial.println(F("Card not detected? Type DIAG and hold the card on the reader for 8 seconds."));

  lastReaderRetryMs = millis();
  lastActivityMs = millis();
}

void loop() {
  clockTick();
  handleSerial();

  // Keep retrying the reader so the board recovers if wiring/power is fixed
  if (!readerReady) {
    if (millis() - lastReaderRetryMs >= READER_RETRY_MS) {
      lastReaderRetryMs = millis();
      if (initReader(true)) {
        Serial.println(F("Tap a card on the reader..."));
      }
    }
    return;
  }

  // Look for a new card / fob
  if (!rfid.PICC_IsNewCardPresent()) {
    // No card right now: quietly re-init the reader every few seconds. This recovers
    // clone boards / weak-power brown-outs that stop radiating after the antenna turns on.
    if (millis() - lastActivityMs >= READER_REARM_MS) {
      lastActivityMs = millis();
      rearmReader();
    }
    return;
  }
  if (!rfid.PICC_ReadCardSerial()) return;

  uint8_t uid[UID_MAX];
  uint8_t uidLen = rfid.uid.size;
  if (uidLen > UID_MAX) uidLen = UID_MAX;
  if (uidLen == 0) {
    rfid.PICC_HaltA();
    rfid.PCD_StopCrypto1();
    return;
  }
  memcpy(uid, rfid.uid.uidByte, uidLen);
  rfid.PICC_HaltA();
  rfid.PCD_StopCrypto1();

  // Guard against the same card being reported twice in a row
  unsigned long now = millis();
  if (lastCardValid && uidLen == lastCardLen &&
      memcmp(uid, lastCardUid, uidLen) == 0 &&
      (now - lastCardMs) < CARD_COOLDOWN_MS) {
    return;
  }

  char uidHex[UID_MAX * 2 + 1];
  uidToHex(uid, uidLen, uidHex);

  lastActivityMs = millis();
  processCard(uid, uidLen, uidHex);

  memcpy(lastCardUid, uid, uidLen);
  lastCardLen = uidLen;
  lastCardMs = millis();
  lastCardValid = true;
}
