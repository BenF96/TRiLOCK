/*
 * =====================================================================================
 * TRILOCK System - ESP32 Main Controller Firmware
 * Hardware: ESP32 Dev Module, MFRC522 RFID (SPI), Adafruit Fingerprint Sensor (UART2),
 *           Solenoid Relay, Buzzer, Status LEDs & Door Limit Switch (GPIO5).
 * Framework: Arduino / ESP32 Core
 * =====================================================================================
 *
 * BUZZER WIRING
 *   Passive piezo (recommended, plays tones):
 *       BUZZER_PIN (GPIO15) --[100R]-- Buzzer (+)   |   Buzzer (-) -- GND
 *   Active buzzer module (fixed internal tone, on/off only):
 *       Set BUZZER_IS_ACTIVE to 1 below, wire I/O -> GPIO15, VCC -> 5V/3V3, GND -> GND.
 *   Loud (>25mA) buzzers must be driven through an NPN transistor (e.g. 2N2222 + 1K base
 *   resistor) or a MOSFET - do not sink the coil current through the ESP32 pin directly.
 *
 *   Strapping pin notes (all keep their default/expected boot state on this wiring, but
 *   worth knowing if you change it further):
 *     GPIO12 (keypad Row 2, MTDI) - must read LOW at reset or the ESP32 will refuse to
 *       boot on 3.3V-flash modules (the overwhelming majority). The keypad library idles
 *       rows LOW, so this is fine as wired.
 *     GPIO15 (BUZZER_PIN, MTDO) - if held HIGH at reset, only silences the UART boot log;
 *       does not block booting. A brief chirp/pulse on power-up is normal.
 *     GPIO2 (LED_GREEN) - must not be pulled HIGH externally during boot/flashing.
 *
 * DOOR LIMIT SWITCH & RELOCK
 *   A lever limit switch on the door frame (COM -> GND, NO -> GPIO5, internal pull-up)
 *   is held pressed while the door is shut. There's no fixed unlock timer: after an
 *   unlock the solenoid stays energized until the switch sees the door open and then
 *   close again, and relocks the moment it closes. If nobody opens the door within
 *   UNOPENED_RELOCK_MS, it relocks anyway. Left open past DOOR_AJAR_ALARM_MS -> continuous
 *   buzzer until the door closes, plus a "LEFT OPEN" alert on the dashboard.
 *   GPIO5 is a strapping pin, but only for SDIO slave timing - reading LOW at boot (door
 *   shut) doesn't affect normal booting.
 *
 * OFFLINE UNLOCK
 *   While online, this device periodically pulls the full RFID+fingerprint+PIN combo
 *   for every enrolled user from GET /api/offline-sync and caches it to flash (LittleFS).
 *   If the server is unreachable (WiFi down, or the request fails/times out), a scan that
 *   completes all three factors is checked against this local cache instead - same
 *   security bar as online (all 3 factors, one user), just verified on-device. Requires
 *   OFFLINE_PIN_SALT below to exactly match TRILOCK_OFFLINE_PIN_SALT in the server's .env.
 *   The door unlocks immediately either way, but an offline grant is queued to flash
 *   and backfilled to POST /api/access/offline-log once the server is reachable again -
 *   see queueOfflineAccessEvent()/flushOfflineQueue() - so it still reaches the dashboard.
 *   No photo is attached to a backfilled event: the ESP32-CAM only captures in real time
 *   off a live serial trigger, and by the time connectivity returns there's no one at the
 *   door left to photograph.
 * =====================================================================================
 */

#include <WiFi.h>
#include <WiFiManager.h>    // Library: "WiFiManager" by tzapu - captive-portal Wi-Fi setup
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <WiFiServer.h>
#include <ArduinoJson.h>
#include <SPI.h>
#include <MFRC522.h>
#include <HardwareSerial.h>
#include <Adafruit_Fingerprint.h>
#include <Keypad.h>          // Library: "Keypad" by Mark Stanley & Alexander Brevig
#include <esp_task_wdt.h>    // ESP32 Hardware Task Watchdog Timer
#include <LittleFS.h>        // On-flash cache for offline credential verification
#include <mbedtls/md.h>      // SHA-256 for offline PIN hashing (bundled with ESP32 core)
#include <vector>            // Offline access-event queue flush (flushOfflineQueue())
#include <algorithm>         // std::min

// Must outlast the longest single HTTPS call between two watchdog feeds: DNS + connect (5s)
// + TLS handshake (TLS_HANDSHAKE_TIMEOUT_S) + response read (HTTP_TIMEOUT_MS).
#define WDT_TIMEOUT_SECONDS 30

// -------------------------------------------------------------------------------------
// FUNCTION PROTOTYPES
// -------------------------------------------------------------------------------------
void unlockDoor();
void lockDoor(const char* remarks);
void releaseSolenoid();
void denyAccess();
void noteUserInput();
void reportLocalDenial(const char* reason);
void updateStatusLeds();
bool isRfidCardPresent();
bool readRfidCard(String &cardUidOut);
void checkRfidCard();
void checkFingerprint();
void checkKeypad();
void onKeypadEvent(char key);
void checkMfaCompletion();
void resetMfaSession();
void printMfaStatus();
void checkDoorSensor();
void checkDoorAjar();
void serviceDoor();
void enrollmentWaitTick();
void checkRemoteUnlockServer();
void triggerCameraCapture(String cameraIp, int accessLogId);
void pollEnrollmentCommand();
void enrollPinOnKeypad(String sessionToken);
void enrollFingerprintOnSensor(String sessionToken);
void enrollRfidOnSensor(String sessionToken);
int sendEnrollmentResult(String type, String token, String status, String valueStr, int valueInt, String errMsg = "");
void sendAccessRequest(String method, String accessType, String cardUid, int fingerprintId, String pinCode = "", const char* denialReason = nullptr);
void syncOfflineCache();
void deleteFingerprintFromSensor(int fingerprintId);
void clearPendingEnrollFinger(int id);
std::vector<int> readCachedFingerprintIds(const char* path, bool* parsedOk = nullptr);
bool tokenMatches(const String& given, const char* expected);
void purgeRevokedFingerprints(const std::vector<int>& oldIds, const std::vector<int>& newIds);
bool attemptOfflineUnlock(String cardUid, int fingerprintId, String pinCode, int &matchedUserId);
void queueOfflineAccessEvent(int userId, String cardUid, int fingerprintId, const char* denialReason, const char* authMethod = nullptr);
void loadBypassCards();
int  findBypassUserId(const String& cardUid);
void flushOfflineQueue();
String sha256Hex(String input);
time_t currentEpoch();
void fetchServerSettings();
void sendDoorStatusUpdate(String status, String remarks, time_t at = 0, long openSeconds = -1);
void addDoorSnapshot(JsonDocument& doc);
void sendHeartbeat();
void armWatchdog();
bool beginServerRequest(HTTPClient& http, WiFiClientSecure& tls, const String& url);
void startRemoteCommandTask();
void processRemoteCommand();
void connectWiFi();
void maintainWiFi();
void checkWifiResetButton();
void checkSerialCommands();
void logIfSlow(const char* what, unsigned long startedMs);
void runKeypadTest();
void runRfidTest();

// -------------------------------------------------------------------------------------
// CONFIGURATION & PINS
// -------------------------------------------------------------------------------------
// Wi-Fi credentials are NOT compiled in - they're entered through the WiFiManager
// captive portal and persisted in NVS by the ESP32 core (see connectWiFi()). On first
// boot (no saved network) the device opens a "TRILOCK-Lock-XXXX" access point: join it,
// and the setup page opens automatically (or browse to 192.168.4.1). If a network IS
// saved but unreachable at boot, the same AP is opened for WIFI_PORTAL_TIMEOUT_S so the
// network can be changed on site, then the device keeps retrying the saved network in
// the background. The portal is non-blocking (serviced from loop()), so the door keeps
// working from the local credential cache the whole time. Hold the BOOT button (GPIO0)
// for WIFI_RESET_HOLD_MS to forget the saved network and reopen the portal.
// Note: the ESP32 radio is 2.4 GHz only - 5 GHz-only networks never show in the scan.
const char* WIFI_PORTAL_PASSWORD = "trilock-setup"; // Setup AP password (min 8 chars)
#define WIFI_PORTAL_TIMEOUT_S    180   // Close the portal after this if a network is saved
#define WIFI_CONNECT_TIMEOUT_S   15    // Per-attempt timeout for the saved network at boot
#define WIFI_SAVE_CONNECT_TIMEOUT_S 10 // Portal "Save" connect runs inside loop() - keep under WDT_TIMEOUT_SECONDS
#define WIFI_RETRY_INTERVAL_MS   10000 // Background reconnect cadence once running
#define WIFI_RESET_BUTTON_PIN    0     // On-board BOOT button (active LOW)
#define WIFI_RESET_HOLD_MS       5000

const char* SERVER_URL     = "https://trilock-lx5t.onrender.com"; // TRILOCK Backend Server IP
const char* DEVICE_API_KEY = "trilock_sec_dev_key_2026"; // Matches TRILOCK_DEVICE_API_KEY

// Must match TRILOCK_OFFLINE_PIN_SALT in the server's .env exactly — used to verify a
// keypad PIN locally, without ever storing the PIN itself in plaintext on the device.
const char* OFFLINE_PIN_SALT = "ab80053da114cdb5b40512dabcb63bbd";

const int DEVICE_ID       = 4; // Device ID in TRILOCK database

// Remote unlock server: Laravel will POST /unlock to this port on the ESP32
#define UNLOCK_SERVER_PORT  8080
// HTTPClient's timeouts don't cover the TLS handshake, whose library default is 120s -
// far past the watchdog. See beginServerRequest().
#define TLS_HANDSHAKE_TIMEOUT_S    5
#define HTTP_TIMEOUT_MS            8000 // One-off event reports (enrollment results, door status)

// Someone is standing at the door waiting on this one - if the server doesn't answer
// within this window, fall back to the offline credential cache instead of leaving them
// standing there for the full HTTP_TIMEOUT_MS.
#define ACCESS_HTTP_TIMEOUT_MS     4000

// Direct LAN call to the ESP32-CAM's own local IP (not the cloud server) to trigger a
// capture - both boards are on the same Wi-Fi network so this should be near-instant;
// a short timeout keeps a camera that's offline/rebooting from stalling the unlock flow.
#define CAMERA_CAPTURE_HTTP_TIMEOUT_MS 2000

// Heartbeat / settings-refresh / offline-sync / enrollment-poll all run periodically from
// the main loop, which is otherwise busy scanning RFID/fingerprint/keypad. A short timeout
// here keeps a slow or unreachable server from stalling live scanning for the full
// HTTP_TIMEOUT_MS on every single background tick - and, since loop() can end up running
// several of these back-to-back in the same pass, keeps their worst-case combined stall
// safely under the hardware watchdog window (each call site also re-feeds the watchdog
// individually as extra headroom - see loop()).
#define BACKGROUND_HTTP_TIMEOUT_MS 3000

// -------------------------------------------------------------------------------------
// OFFLINE CREDENTIAL CACHE
// -------------------------------------------------------------------------------------
// Full RFID+fingerprint+PIN combos for every fully-enrolled active user, synced from
// GET /api/offline-sync and cached on flash (LittleFS) so the door still unlocks for a
// registered user with all 3 factors even when the server or WiFi is unreachable. The
// security bar for the offline path is identical to online: all three factors, matched
// to the same user. Nothing is relaxed to single-factor.
#define OFFLINE_CACHE_PATH        "/offline_cache.json"
#define OFFLINE_CACHE_TMP_PATH    "/offline_cache.tmp"   // Download target, swapped in once valid
// Live remote commands: how long the server holds each request open, and how much longer to
// wait for its answer. The server's cap for the former is 25s.
#define REMOTE_WAIT_S              20
#define REMOTE_WAIT_TIMEOUT_MS     28000
#define REMOTE_RETRY_MS            3000   // After a failed request
#define REMOTE_UNSUPPORTED_RETRY_MS 60000 // After a 404 - server without this endpoint yet

#define OFFLINE_SYNC_INTERVAL_MS  300000  // Re-sync every 5 minutes while online
#define OFFLINE_CACHE_DOC_SIZE    24576   // ~24KB - fits a few hundred synced users

// -------------------------------------------------------------------------------------
// OFFLINE ACCESS EVENT QUEUE (backfill sync)
// -------------------------------------------------------------------------------------
// Every offline-granted unlock (server unreachable at the time) is appended here as one
// JSON line, then flushed to POST /api/access/offline-log once the server is reachable
// again - otherwise the event would unlock the door but never appear on the dashboard.
// No photo is captured for these: the capture window is real-time only (the CAM is
// triggered by a live serial command tied to the person standing at the door), so by the
// time connectivity returns and the event backfills, there is no one left to photograph.
#define OFFLINE_QUEUE_PATH         "/offline_queue.jsonl"
#define OFFLINE_QUEUE_MAX_ENTRIES  50     // Bound flash usage if the device stays offline a long time
#define OFFLINE_QUEUE_GRANT_RESERVE 10    // Slots only grants may use (see queueOfflineAccessEvent())
#define OFFLINE_QUEUE_FLUSH_INTERVAL_MS 45000
// Entries sent per flush tick. Each is a blocking HTTPS POST of up to a few seconds, so
// flushing a full queue in one pass could run far past the watchdog - and a reboot
// mid-flush re-sent everything already delivered, since the file is rewritten only after.
#define OFFLINE_QUEUE_FLUSH_BATCH  5

// -------------------------------------------------------------------------------------
// 4×3 MATRIX KEYPAD
// -------------------------------------------------------------------------------------
// Wiring:
//   Rows (INPUT_PULLUP, read by the library): R1=GPIO32, R2=GPIO12, R3=GPIO14, R4=GPIO26
//   Cols (driven OUTPUT by the library, pulsed LOW to scan): C1=GPIO25, C2=GPIO33, C3=GPIO27
// Keys:  1 2 3 / 4 5 6 / 7 8 9 / * 0 #
//
// The Keypad library (chris--a/Keypad, Keypad.cpp::scanKeys()) drives each COLUMN pin as
// OUTPUT to pulse it LOW/HIGH while reading ROW pins as INPUT_PULLUP — the reverse of what
// the pin names suggest. Column pins must therefore be regular GPIOs capable of digital
// output. GPIO34-39 are input-only on the ESP32 (no output driver at all) and must never be
// used as a column pin — using GPIO35 here previously threw a "GPIO output gpio_num error"
// on every scan (every loop() iteration) and silently failed to detect that column's keys.
//
// Install library: Arduino IDE → Library Manager → search "Keypad" (by Mark Stanley)
// -------------------------------------------------------------------------------------

const byte KEYPAD_ROWS = 4;
const byte KEYPAD_COLS = 3;

const char KEYPAD_KEYS[KEYPAD_ROWS][KEYPAD_COLS] = {
  {'1', '2', '3'},
  {'4', '5', '6'},
  {'7', '8', '9'},
  {'*', '0', '#'}
};

byte rowPins[KEYPAD_ROWS] = {32, 12, 14, 26}; // R1-R4
byte colPins[KEYPAD_COLS] = {25, 33, 27};     // C1-C3

// The stock Keypad scan was written for 16 MHz AVRs: it reads the rows the instant a
// column is pulled LOW, and leaves every other column floating (plain INPUT). On a
// 240 MHz ESP32 that read lands before the lines settle, and a floating column picks up
// the edge of its neighbour - with '#' held, pulling the '*' column LOW coupled into the
// floating '#' column and dragged row 4 down, so '#' read as '*'; '0' flickered between
// pressed and released on successive scans and one press typed up to 8 digits.
// This subclass hooks the library's (virtual) pin I/O:
//   - every column level change waits KEYPAD_SETTLE_US before the rows are read
//   - an idle column is held HIGH by its internal pull-up instead of floating. (Not
//     driven HIGH: two keys pressed in the same row would then short a HIGH output
//     straight into the LOW one.)
#define KEYPAD_SETTLE_US 30

class SettledKeypad : public Keypad {
public:
  SettledKeypad(char* userKeymap, byte* row, byte* col, byte numRows, byte numCols)
    : Keypad(userKeymap, row, col, numRows, numCols) {}

  void pin_mode(byte pinNum, byte mode) override {
    // The library releases a column with pin_mode(INPUT) - give it a defined level.
    if (mode == INPUT && isColumnPin(pinNum)) mode = INPUT_PULLUP;
    pinMode(pinNum, mode);
  }

  void pin_write(byte pinNum, boolean level) override {
    digitalWrite(pinNum, level);
    if (isColumnPin(pinNum)) delayMicroseconds(KEYPAD_SETTLE_US);
  }

private:
  static bool isColumnPin(byte pinNum) {
    for (byte c = 0; c < KEYPAD_COLS; c++) if (colPins[c] == pinNum) return true;
    return false;
  }
};

SettledKeypad keypad(makeKeymap(KEYPAD_KEYS), rowPins, colPins, KEYPAD_ROWS, KEYPAD_COLS);

// PIN entry state machine. No idle/session timeouts: staged credentials are kept until
// all three are in, the attempt is decided, or '*' clears them.
#define PIN_MAX_LEN        8     // Maximum PIN digit count
#define KEYPAD_RESET_HOLD_MS 5000 // ms: hold '*' this long to restart the controller (tap = clear entry)
#define KEYPAD_DEBOUNCE_MS   40   // ms: key must read stable this long (see setup())

String  pinBuffer = "";           // Digits entered so far (plain text, in RAM only)
bool    pinEntryActive = false;   // True while user is mid-entry

// Admin-designated bypass cards (RFID Cards page -> lightning button), loaded from the
// offline cache's "bypass_cards" list. The normal 3-factor flow is untouched for every
// other card; only a card on this list unlocks on a tap alone (verified by the server
// while online, matched against this synced list while offline).
struct BypassCard {
  String uid;
  int    userId;
};
std::vector<BypassCard> bypassCards;

// 3-Factor Authentication Session State
String        currentMfaCardUid     = "";
int           currentMfaFingerId    = 0;
String        currentMfaPin         = "";
bool          mfaSessionActive      = false;

// Freshly-enrolled fingerprint slot, exempted from purgeRevokedFingerprints()'s orphan
// sweep for a grace window (see enrollFingerprintOnSensor()/purgeRevokedFingerprints()).
// The physical template is stored on-sensor the moment enrollment finishes, but the DB
// row (and so /api/offline-sync's active_fingerprint_ids) isn't written until the admin
// completes every remaining step of the enrollment wizard and commits - which can easily
// take longer than the 5-minute periodic sync, otherwise wiping the slot before it's
// ever recorded as active.
// Each user enrolls two fingers (two slots, one command each), so several slots can be
// pending at once - finger 1's must stay protected while finger 2 is scanned, plus room
// for retries. The oldest entry is reused once all are taken.
#define FINGERPRINT_ENROLL_GRACE_MS 900000 // 15 minutes to finish the rest of the wizard
#define PENDING_ENROLL_SLOTS        4
struct PendingEnrollFinger { int id; unsigned long ms; };
PendingEnrollFinger pendingEnrollFingers[PENDING_ENROLL_SLOTS] = {};

// scan_id of the fingerprint command being run. Echoed in its result so the server can
// refuse a late result from a scan the admin already skipped or restarted.
String currentFpScanId = "";

// Short LED blink to confirm each keypress (non-blocking)
#define KEY_BLINK_MS 80
unsigned long keyBlinkStart = 0;
bool keyBlinkActive = false;

// Pin Definitions
// RFID (MFRC522) is on an explicit, non-default SPI bus — SPI.begin() below is called
// with these exact pins so it can't silently collide with the keypad or anything else
// on the default VSPI pins (18/19/23).
#define SS_PIN          2   // MFRC522 RFID SDA/SS Pin
#define SCK_PIN         18  // MFRC522 SPI Clock
#define MOSI_PIN        23  // MFRC522 SPI MOSI
#define MISO_PIN        19  // MFRC522 SPI MISO
#define RST_PIN         4   // MFRC522 RFID Reset Pin
#define RELAY_PIN       13  // Solenoid Lock Relay Control Pin (active LOW relay module)
#define RELAY_ENERGIZE  LOW   // level that energizes the solenoid (unlocked)
#define RELAY_RELEASE   HIGH  // level that releases the solenoid (locked)
#define BUZZER_PIN      15  // Piezo Buzzer Pin
// Was GPIO2 - that's SS_PIN above (MFRC522 chip-select). Sharing it with the LED meant
// every digitalWrite(LED_GREEN, ...) toggled the RFID reader's SPI CS line as a side
// effect outside the MFRC522 library's control, corrupting SPI transactions and making
// card scans unreliable/fail. Moved to GPIO21 - free, not a boot-strapping pin, and not
// used anywhere else in this pin map. Requires moving the physical LED wire to match.
#define LED_GREEN       21  // Status LED Green (Access Granted)
#define LED_RED         22  // Status LED Red (Access Denied)

// Door limit switch - drives relock (see DOOR LIMIT SWITCH & RELOCK above). GPIO23 is
// NOT free - it's MOSI_PIN above, shared with the RFID reader's SPI bus - so the switch
// uses GPIO5 (unused anywhere else in this pin map). Wire COM -> GND and the NO contact
// -> GPIO5 so the pin reads LOW while the lever is pressed (door shut). If you wire the
// NC contact instead, flip LIMIT_SWITCH_CLOSED_LEVEL to HIGH.
#define LIMIT_SWITCH_PIN          5
#define LIMIT_SWITCH_CLOSED_LEVEL LOW
#define UNOPENED_RELOCK_MS        30000 // Relock if the door is never opened after an unlock

// Buzzer Behaviour
#define BUZZER_IS_ACTIVE     0     // 0 = passive piezo (PWM tones), 1 = active buzzer (on/off)
#define BUZZER_LEDC_CHANNEL  0     // LEDC channel reserved for the buzzer (ESP32 core 2.x)
#define BUZZER_LEDC_BITS     8     // PWM resolution
// 1 = the buzzer only sounds the credential-scan chirp, the access-denied beeps, the
// '*' clear / restart tones, the 1s unlock / 1s lock tones and the continuous
// door-left-open alarm; every other sound (keypad errors, boot, Wi-Fi) is silenced.
// Set 0 to restore them.
#define BUZZER_DOOR_EVENTS_ONLY 1
#define DOOR_AJAR_ALARM_MS   15000 // Sound the alarm if the door stays open this long
#define DOOR_DEBOUNCE_MS     80    // Limit switch debounce window (lever bounce on impact)

// Periodic task intervals (ms)
#define HEARTBEAT_INTERVAL_MS       30000  // 30s device keep-alive ping
#define SETTINGS_REFRESH_INTERVAL_MS 60000 // 60s settings re-fetch

// Hardware Serial 2 for R307 / AS608 Fingerprint Sensor
HardwareSerial mySerial(2);
Adafruit_Fingerprint finger = Adafruit_Fingerprint(&mySerial);
MFRC522 rfid(SS_PIN, RST_PIN);

// Inbound HTTP server for remote unlock back-channel from Laravel
WiFiServer unlockServer(UNLOCK_SERVER_PORT);
WiFiManager wm; // Global so the non-blocking setup portal can be serviced from loop()

// Global Variables & Timers
bool doorClosed = true;             // Debounced limit switch state
bool doorOpenedSinceUnlock = false; // Relock waits for an open -> close cycle
bool isDoorUnlocked = false;
unsigned long unlockedAt = 0;       // When the solenoid was last energized

// Settings toggles fetched from GET /api/settings (see fetchServerSettings()) - default
// to their DB defaults so behavior is unchanged until the first successful fetch.
bool autoLockEnabled     = true; // "Auto-Relock Mechanism": re-engage solenoid when the door closes again
bool cameraEnabled       = true; // "ESP32-CAM Snapshot": master switch for triggering any capture at all
bool captureEntryEnabled = true; // "Record Entry Captures": also capture on successful/granted entries

// Limit switch debounce / ajar tracking
bool rawDoorClosed = true;
unsigned long doorChangeTimer = 0;
unsigned long doorOpenedAt = 0;
bool doorAjarAlarmActive = false;

// Red LED lit by denyAccess(). No timer - it stays on until the next scan/keypress or
// an unlock (see noteUserInput()). There's no brute-force lockout either: every attempt
// is checked, however many failed before it.
bool ledRedActive = false;

// Staged credentials never expire, so a half-finished entry someone walked away from
// would otherwise hold off the background polls in loop() forever (the device would
// drop offline on the dashboard). Polls are only deferred while input is this recent.
#define INPUT_ACTIVE_MS 30000
unsigned long lastInputMs = 0;

// Periodic task timestamps
unsigned long lastHeartbeatMs = 0;
unsigned long lastSettingsRefreshMs = 0;
unsigned long lastOfflineSyncMs = 0;
unsigned long lastOfflineFlushMs = 0;

// Tracks whether the offline access-event queue file currently has anything in it, kept
// in RAM so flushOfflineQueue() can skip touching LittleFS entirely on its (common) empty
// case - LittleFS.exists()/open() on a missing path logs a VFS-level error every time,
// which would otherwise spam the serial log every OFFLINE_QUEUE_FLUSH_INTERVAL_MS.
bool offlineQueuePending = false;

// Set from each heartbeat's "enrollment_active": whether an enrollment wizard session is
// open for this lock, i.e. whether to poll for enrollment commands (see loop()). Starts
// true, and stays true if the server doesn't send the flag (older server) - that's the
// previous always-poll behaviour, so enrollment can't break whichever side deploys first.
bool enrollmentSessionOpen = true;

// Live remote commands (see remoteCommandTask()). The task only does the networking: it
// hands each command to loop(), which alone touches the door state and relay, and loop()
// hands it back once it's done so the task can confirm it to the server.
struct RemoteCommand {
  char id[41];
  bool unlock;
};
QueueHandle_t remoteCommandQueue = nullptr; // task -> loop()
QueueHandle_t remoteDoneQueue    = nullptr; // loop() -> task
String lastRemoteCommandId = "";            // loop() only - a command never runs twice

// -------------------------------------------------------------------------------------
// BUZZER SUBSYSTEM
// -------------------------------------------------------------------------------------
// Tones are played by a small non-blocking sequencer: buzzerPlay() starts a pattern and
// returns immediately, buzzerUpdate() (run by its own FreeRTOS task) advances it note by note. This
// keeps RFID / fingerprint / door polling responsive while the buzzer is sounding.

struct BuzzerNote {
  uint16_t freq;  // Hz, 0 = silent rest
  uint16_t ms;    // note length in milliseconds
};

#define NOTE_COUNT(arr) (sizeof(arr) / sizeof((arr)[0]))

// Priority levels - a pattern never interrupts one with a higher priority.
#define BZ_PRIO_INFO   0  // chirps, acknowledgements
#define BZ_PRIO_EVENT  1  // access granted / denied / lock
#define BZ_PRIO_ALARM  2  // door left open, tamper

// Sound Patterns
static const BuzzerNote SND_BOOT[]      = {{1200, 90}, {0, 40}, {1600, 90}, {0, 40}, {2000, 140}};
static const BuzzerNote SND_WIFI_OK[]   = {{2000, 70}, {0, 40}, {2600, 110}};
static const BuzzerNote SND_WIFI_FAIL[] = {{700, 160}, {0, 90}, {500, 260}};
static const BuzzerNote SND_SCAN[]      = {{2400, 45}};
static const BuzzerNote SND_GRANTED[]   = {{2000, 130}, {0, 50}, {2600, 190}};
static const BuzzerNote SND_DENIED[]    = {{500, 200}, {0, 90}, {400, 340}};
static const BuzzerNote SND_ERROR[]     = {{800, 80}, {0, 60}, {800, 80}, {0, 60}, {800, 80}};
static const BuzzerNote SND_REMOTE[]    = {{1800, 80}, {0, 40}, {2200, 80}, {0, 40}, {2600, 120}};
static const BuzzerNote SND_DOOR_UNLOCK[] = {{2000, 1000}}; // single continuous 1s tone on unlock
static const BuzzerNote SND_DOOR_LOCK[]   = {{1400, 1000}}; // single continuous 1s tone on lock
static const BuzzerNote SND_AJAR[]        = {{2800, 1000}}; // looped = continuous tone until the door closes
static const BuzzerNote SND_ACCESS_DENIED[] = {{400, 250}, {0, 100}, {400, 250}, {0, 100}, {400, 250}}; // 3 low beeps
static const BuzzerNote SND_CLEARED[]  = {{1200, 70}, {0, 60}, {1200, 70}};                    // '*' tap - entry cleared
static const BuzzerNote SND_RESTART[]  = {{1600, 150}, {0, 60}, {1200, 150}, {0, 60}, {800, 300}}; // '*' held - rebooting

// Sequencer state - shared between loop() and the buzzer task, guarded by bzMutex.
static const BuzzerNote* bzSeq = nullptr;
static uint8_t  bzLen        = 0;
static uint8_t  bzIndex      = 0;
static int16_t  bzRepeats    = 0;   // -1 = loop forever, otherwise remaining repeats
static uint8_t  bzPriority   = BZ_PRIO_INFO;
static volatile bool bzPlaying = false;
static unsigned long bzNoteStart = 0;
static bool     buzzerMuted  = false;

// True while an enrollment command is running (see EnrollmentModeScope) - lets the
// enrollment tones through BUZZER_DOOR_EVENTS_ONLY.
static bool enrollmentModeActive = false;
struct EnrollmentModeScope {
  EnrollmentModeScope()  { enrollmentModeActive = true; }
  ~EnrollmentModeScope() { enrollmentModeActive = false; }
};
static SemaphoreHandle_t bzMutex = nullptr;

void buzzerTask(void*);

void buzzerInit() {
  bzMutex = xSemaphoreCreateMutex();
#if BUZZER_IS_ACTIVE
  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(BUZZER_PIN, LOW);
#elif ESP_ARDUINO_VERSION_MAJOR >= 3
  ledcAttach(BUZZER_PIN, 2000, BUZZER_LEDC_BITS);
  ledcWrite(BUZZER_PIN, 0);
#else
  ledcSetup(BUZZER_LEDC_CHANNEL, 2000, BUZZER_LEDC_BITS);
  ledcAttachPin(BUZZER_PIN, BUZZER_LEDC_CHANNEL);
  ledcWrite(BUZZER_LEDC_CHANNEL, 0);
#endif

  // The sequencer runs in its own task so a tone ends on time even while loop() is
  // stuck in a blocking HTTPClient call - driven from loop(), lockDoor()'s 1s tone
  // lasted as long as the door-status request after it (several seconds on a cold
  // server), which sounded like a continuous buzz.
  xTaskCreatePinnedToCore(buzzerTask, "buzzer", 4096, nullptr, 2, nullptr, 1);
}

// Drive the buzzer at the given frequency (0 = silence).
void buzzerOutput(uint16_t freq) {
  if (buzzerMuted) freq = 0;

#if BUZZER_IS_ACTIVE
  digitalWrite(BUZZER_PIN, freq > 0 ? HIGH : LOW);
#elif ESP_ARDUINO_VERSION_MAJOR >= 3
  if (freq > 0) ledcWriteTone(BUZZER_PIN, freq);
  else          ledcWrite(BUZZER_PIN, 0);
#else
  if (freq > 0) ledcWriteTone(BUZZER_LEDC_CHANNEL, freq);
  else          ledcWrite(BUZZER_LEDC_CHANNEL, 0);
#endif
}

// Caller must hold bzMutex.
static void buzzerStopLocked() {
  bzPlaying  = false;
  bzSeq      = nullptr;
  bzPriority = BZ_PRIO_INFO;
  buzzerOutput(0);
}

void buzzerStop() {
  xSemaphoreTake(bzMutex, portMAX_DELAY);
  buzzerStopLocked();
  xSemaphoreGive(bzMutex);
}

// Start a pattern without blocking. repeats: 0 = play once, -1 = loop until buzzerStop().
// Returns false if the request was dropped in favour of a more important sound.
bool buzzerPlay(const BuzzerNote* seq, uint8_t len, int16_t repeats, uint8_t priority) {
  if (len == 0) return false;
#if BUZZER_DOOR_EVENTS_ONLY
  // Enrollment is exempt: with its start / success / rejected tones filtered out, the
  // person at the keypad had no cue that the lock was ready or that a PIN was refused.
  if (!enrollmentModeActive &&
      seq != SND_SCAN && seq != SND_DOOR_UNLOCK && seq != SND_DOOR_LOCK && seq != SND_AJAR &&
      seq != SND_ACCESS_DENIED && seq != SND_CLEARED && seq != SND_RESTART) return false;
#endif

  xSemaphoreTake(bzMutex, portMAX_DELAY);
  if (bzPlaying && priority < bzPriority) { // never talk over a more important sound
    xSemaphoreGive(bzMutex);
    return false;
  }

  bzSeq       = seq;
  bzLen       = len;
  bzIndex     = 0;
  bzRepeats   = repeats;
  bzPriority  = priority;
  bzPlaying   = true;
  bzNoteStart = millis();
  buzzerOutput(bzSeq[0].freq);
  xSemaphoreGive(bzMutex);
  return true;
}

// Advance the sequencer - called every few ms by buzzerTask().
void buzzerUpdate() {
  xSemaphoreTake(bzMutex, portMAX_DELAY);
  if (bzPlaying && millis() - bzNoteStart >= bzSeq[bzIndex].ms) {
    bzIndex++;
    if (bzIndex >= bzLen && bzRepeats == 0) {
      buzzerStopLocked();
    } else {
      if (bzIndex >= bzLen) {
        if (bzRepeats > 0) bzRepeats--;
        bzIndex = 0;
      }
      bzNoteStart = millis();
      buzzerOutput(bzSeq[bzIndex].freq);
    }
  }
  xSemaphoreGive(bzMutex);
}

void buzzerTask(void*) {
  for (;;) {
    buzzerUpdate();
    vTaskDelay(pdMS_TO_TICKS(5));
  }
}

// Blocking variant - waits for the pattern to finish before returning.
void buzzerPlayNow(const BuzzerNote* seq, uint8_t len) {
  if (!buzzerPlay(seq, len, 0, BZ_PRIO_INFO)) return;
  while (bzPlaying) delay(2);
}

// KEYTEST: for 30s, prints every key the matrix scan sees and ALL keys it sees pressed
// at that moment. A healthy keypad shows exactly one key per press, matching the label.
// Two keys at once (e.g. "* #" when only # is pressed) = those wires are shorted; a
// different key than pressed = that wire is on the wrong GPIO; a burst of PRESSED/
// RELEASED from one press = a loose/bouncing contact. Bench use only - it prints the
// actual keys, so don't run it while someone types a real PIN.
void runKeypadTest() {
  Serial.println("KEYTEST: press each key one at a time (30s). Layout: 1 2 3 / 4 5 6 / 7 8 9 / * 0 #");
  unsigned long startMs = millis();
  while (millis() - startMs < 30000) {
    if (keypad.getKeys()) {
      bool changed = false;
      for (int i = 0; i < LIST_MAX; i++) {
        if (keypad.key[i].stateChanged) {
          changed = true;
          const char* state = keypad.key[i].kstate == PRESSED  ? "PRESSED"
                            : keypad.key[i].kstate == HOLD     ? "HOLD"
                            : keypad.key[i].kstate == RELEASED ? "RELEASED" : "IDLE";
          Serial.printf("  key '%c' %s\n", keypad.key[i].kchar, state);
        }
      }
      if (changed) {
        String down = "";
        for (int i = 0; i < LIST_MAX; i++) {
          if (keypad.key[i].kstate == PRESSED || keypad.key[i].kstate == HOLD) {
            down += keypad.key[i].kchar;
            down += ' ';
          }
        }
        Serial.printf("  -> currently down: [ %s]\n", down.c_str());
      }
    }
    esp_task_wdt_reset();
    delay(5);
  }
  Serial.println("KEYTEST done.");
}

// RFIDTEST: reader health, then 30s of scanning with NOTHING else running (no network,
// no keypad/fingerprint), printing every detection and read result. A card that shows
// up here but not in normal operation means the main loop is too busy/blocked to scan;
// one that doesn't show up here either is a reader / antenna / power / card problem.
void runRfidTest() {
  byte version = rfid.PCD_ReadRegister(MFRC522::VersionReg);
  byte txControl = rfid.PCD_ReadRegister(MFRC522::TxControlReg);
  Serial.printf("RFIDTEST: VersionReg=0x%02X (%s), antenna %s (TxControlReg=0x%02X), gain=0x%02X\n",
                version,
                (version == 0x00 || version == 0xFF) ? "NOT RESPONDING on SPI" : "responding",
                (txControl & 0x03) == 0x03 ? "ON" : "OFF", txControl,
                rfid.PCD_GetAntennaGain());
  if ((txControl & 0x03) != 0x03) {
    Serial.println("RFIDTEST: antenna was off - turning it on.");
    rfid.PCD_AntennaOn();
  }

  Serial.println("RFIDTEST: tap / hold a card on the reader (30s)...");
  unsigned long startMs = millis();
  unsigned long polls = 0;
  int detections = 0, reads = 0;
  while (millis() - startMs < 30000) {
    polls++;
    if (isRfidCardPresent()) {
      detections++;
      MFRC522::StatusCode st = rfid.PICC_Select(&rfid.uid);
      if (st == MFRC522::STATUS_OK) {
        reads++;
        String uid = "";
        for (byte i = 0; i < rfid.uid.size; i++) {
          if (rfid.uid.uidByte[i] < 0x10) uid += "0";
          uid += String(rfid.uid.uidByte[i], HEX);
          if (i < rfid.uid.size - 1) uid += " ";
        }
        uid.toUpperCase();
        Serial.printf("  %5lums  card read OK: %s (SAK 0x%02X)\n", millis() - startMs, uid.c_str(), rfid.uid.sak);
        rfid.PICC_HaltA();
        rfid.PCD_StopCrypto1();
        delay(300); // don't flood while the card rests on the reader
      } else {
        Serial.printf("  %5lums  card detected, UID read FAILED: %s\n", millis() - startMs,
                      (const char*)MFRC522::GetStatusCodeName(st));
      }
    }
    esp_task_wdt_reset();
    delay(10);
  }
  Serial.printf("RFIDTEST done: %lu polls, %d detections, %d successful reads.\n", polls, detections, reads);
}

// Serial commands for bench checks:
//   BUZZER_TEST - plays the unlock then the lock tone without touching the solenoid
//   STATUS      - prints the limit switch reading, lock state and Wi-Fi
//   KEYTEST     - 30s keypad matrix diagnostic (see runKeypadTest())
//   RFIDTEST    - reader health + 30s isolated RFID scan (see runRfidTest())
void checkSerialCommands() {
  if (!Serial.available()) return;
  String cmd = Serial.readStringUntil('\n');
  cmd.trim();
  if (cmd == "BUZZER_TEST") {
    Serial.printf("Buzzer test on GPIO%d (%s, muted=%d): unlock tone...\n", BUZZER_PIN,
                  BUZZER_IS_ACTIVE ? "active" : "passive/PWM", buzzerMuted);
    buzzerPlay(SND_DOOR_UNLOCK, NOTE_COUNT(SND_DOOR_UNLOCK), 0, BZ_PRIO_EVENT);
    while (bzPlaying) delay(5);
    delay(500);
    Serial.println("Buzzer test: lock tone...");
    buzzerPlay(SND_DOOR_LOCK, NOTE_COUNT(SND_DOOR_LOCK), 0, BZ_PRIO_EVENT);
    while (bzPlaying) delay(5);
    Serial.println("Buzzer test done.");
  } else if (cmd == "KEYTEST") {
    runKeypadTest();
  } else if (cmd == "RFIDTEST") {
    runRfidTest();
  } else if (cmd == "STATUS") {
    Serial.printf("Limit switch GPIO%d raw=%d -> door %s | solenoid %s | auto-lock %s | Wi-Fi %s %s\n",
                  LIMIT_SWITCH_PIN, digitalRead(LIMIT_SWITCH_PIN), doorClosed ? "CLOSED" : "OPEN",
                  isDoorUnlocked ? "UNLOCKED" : "LOCKED", autoLockEnabled ? "on" : "off",
                  WiFi.status() == WL_CONNECTED ? "connected" : "down",
                  WiFi.localIP().toString().c_str());
  }
}

void buzzerSetMuted(bool muted) {
  buzzerMuted = muted;
  if (muted) buzzerStop();
}

// -------------------------------------------------------------------------------------
// SETUP FUNCTION
// -------------------------------------------------------------------------------------
void setup() {
  Serial.begin(115200);
  delay(500);
  // 1=power-on 3=software 4=panic 5=int WDT 6=task WDT 7=other WDT 9=brownout
  Serial.printf("Boot - reset reason: %d\n", (int)esp_reset_reason());

  // Initialize GPIO Pins
  // Core 3.x ignores digitalWrite() on a pin that isn't an OUTPUT yet, and
  // pinMode(OUTPUT) drives LOW - which energizes the active-LOW relay. Set the
  // locked level immediately after so the pin is only LOW for microseconds,
  // far too short for the relay to pull in
  pinMode(RELAY_PIN, OUTPUT);
  digitalWrite(RELAY_PIN, RELAY_RELEASE); // Solenoid Locked (De-energized)

  pinMode(LED_GREEN, OUTPUT);
  pinMode(LED_RED, OUTPUT);

  digitalWrite(LED_GREEN, LOW);
  digitalWrite(LED_RED, LOW);

  // Initialize Buzzer
  buzzerInit();
  buzzerPlayNow(SND_BOOT, NOTE_COUNT(SND_BOOT));
  Serial.println("Buzzer Initialized.");

  pinMode(LIMIT_SWITCH_PIN, INPUT_PULLUP);
  // Seed the switch state so we do not fire a bogus event on the first loop
  doorClosed    = digitalRead(LIMIT_SWITCH_PIN) == LIMIT_SWITCH_CLOSED_LEVEL;
  rawDoorClosed = doorClosed;
  if (!doorClosed) doorOpenedAt = millis();
  Serial.printf("Door limit switch: %s\n", doorClosed ? "CLOSED" : "OPEN");

  // Initialize SPI & MFRC522 RFID Reader (explicit pins - do not share the default
  // VSPI pins with anything else, see Pin Definitions above)
  SPI.begin(SCK_PIN, MISO_PIN, MOSI_PIN, SS_PIN);
  rfid.PCD_Init();
  // Maximize antenna gain (48dB) for highest detection range and reliability with tags/fobs
  rfid.PCD_SetAntennaGain(MFRC522::RxGain_max);
  // PCD_Init() returns void - it can't tell us whether the reader is actually answering
  // over SPI. Read the version register directly: a real MFRC522 reports 0x91 or 0x92;
  // 0x00 or 0xFF means nothing is responding on the bus (bad wiring/power/CS conflict),
  // so this is the one line that actually confirms the reader is alive, not just that
  // PCD_Init() was called.
  byte rfidVersion = rfid.PCD_ReadRegister(MFRC522::VersionReg);
  if (rfidVersion == 0x00 || rfidVersion == 0xFF) {
    Serial.printf("WARNING: MFRC522 not responding on SPI (VersionReg=0x%02X) - check wiring/power. RFID scanning will not work.\n", rfidVersion);
  } else {
    Serial.printf("MFRC522 RFID Reader Initialized (VersionReg=0x%02X, Gain=Max).\n", rfidVersion);
  }

  // Holding '*' for KEYPAD_RESET_HOLD_MS restarts the controller (see onKeypadEvent())
  keypad.setHoldTime(KEYPAD_RESET_HOLD_MS);
  // Library default is 10ms, shorter than a worn membrane contact's bounce - one press of
  // '0' registered as 8 separate digits. 40ms is still far faster than anyone types.
  keypad.setDebounceTime(KEYPAD_DEBOUNCE_MS);
  keypad.addEventListener(onKeypadEvent);

  // Initialize Fingerprint Sensor (UART2: RX2=GPIO17 <- sensor TX, TX2=GPIO16 -> sensor RX)
  mySerial.begin(57600, SERIAL_8N1, 17, 16);
  finger.begin(57600);
  // R307/AS608 modules take a moment to start answering after power-up. Checked once,
  // this reported "not responding" on some boots and not others; retry for ~2s first.
  bool fingerOk = false;
  for (int attempt = 0; attempt < 8 && !fingerOk; attempt++) {
    fingerOk = finger.verifyPassword();
    if (!fingerOk) delay(250);
  }
  if (fingerOk) {
    Serial.println("Fingerprint Sensor Found & Verified!");
  } else {
    Serial.println("Warning: Fingerprint Sensor not responding.");
    buzzerPlayNow(SND_ERROR, NOTE_COUNT(SND_ERROR));
  }

  // Mount the offline credential cache filesystem (format on first boot / corruption)
  if (!LittleFS.begin(true)) {
    Serial.println("Warning: LittleFS mount failed - offline unlock will be unavailable.");
  }
  // One-time check (a repeated exists()/open() on a missing path logs VFS noise, so this
  // is deliberately done once at boot rather than on every flushOfflineQueue() tick).
  offlineQueuePending = LittleFS.exists(OFFLINE_QUEUE_PATH);

  // Connect to Wi-Fi Network (opens the non-blocking setup portal if the connect fails).
  // The saved-network connect blocks for up to WIFI_CONNECT_TIMEOUT_S, so this runs
  // before the task watchdog is armed below.
  pinMode(WIFI_RESET_BUTTON_PIN, INPUT_PULLUP);
  connectWiFi();

  // Wall-clock time for offline access events (see currentEpoch()). SNTP runs in the
  // background and keeps retrying, so this is safe to call even while Wi-Fi is down.
  configTime(0, 0, "pool.ntp.org", "time.google.com");

  // Fetch initial settings and offline credential cache from TRILOCK Server
  fetchServerSettings();
  syncOfflineCache();
  loadBypassCards(); // also covers a failed sync - falls back to the last cached list
  lastOfflineSyncMs = millis();

  // Start the inbound HTTP server for remote unlock back-channel
  unlockServer.begin();
  Serial.printf("Remote unlock server listening on port %d\n", UNLOCK_SERVER_PORT);

  // Stamp initial timers so the first periodic task fires after the interval, not immediately
  lastHeartbeatMs      = millis();
  lastSettingsRefreshMs = millis();
  lastOfflineFlushMs    = millis();

  armWatchdog();

  // Send initial heartbeat to mark device online
  sendHeartbeat();

  startRemoteCommandTask();
}

// Subscribes loop() to the hardware task watchdog with our own timeout. On core 3.x ESP-IDF
// has already started the watchdog (5s, panic) before setup() runs, so esp_task_wdt_init()
// fails with ESP_ERR_INVALID_STATE and leaves it at 5s - short enough for one slow HTTPS
// call to reboot the lock. It has to be reconfigured instead.
void armWatchdog() {
#if ESP_ARDUINO_VERSION_MAJOR >= 3
  esp_task_wdt_config_t twdtConfig = {
    .timeout_ms = WDT_TIMEOUT_SECONDS * 1000,
    .idle_core_mask = 0,
    .trigger_panic = true,
  };
  esp_err_t err = esp_task_wdt_reconfigure(&twdtConfig);
  if (err == ESP_ERR_INVALID_STATE) err = esp_task_wdt_init(&twdtConfig); // not started yet
#else
  esp_err_t err = esp_task_wdt_init(WDT_TIMEOUT_SECONDS, true);
#endif
  esp_err_t addErr = esp_task_wdt_add(NULL);
  if (err == ESP_OK && addErr == ESP_OK) {
    Serial.printf("Hardware Task Watchdog Timer (%ds) Armed.\n", WDT_TIMEOUT_SECONDS);
  } else {
    Serial.printf("WARNING: watchdog setup failed (config: %s, subscribe: %s).\n",
                  esp_err_to_name(err), esp_err_to_name(addErr));
  }
}

// -------------------------------------------------------------------------------------
// MAIN LOOP
// -------------------------------------------------------------------------------------
// While a background network call runs, loop() is stuck in it - no RFID, keypad or
// fingerprint scanning. Log the ones long enough for a quick card tap to be missed.
#define SLOW_CALL_LOG_MS 800
void logIfSlow(const char* what, unsigned long startedMs) {
  unsigned long took = millis() - startedMs;
  if (took >= SLOW_CALL_LOG_MS) {
    Serial.printf("[loop] %s took %lums - card/keypad/fingerprint not scanned meanwhile\n", what, took);
  }
}

void loop() {
  // Feed Hardware Watchdog Timer
  esp_task_wdt_reset();

  // Maintain Wi-Fi Connection (non-blocking) and watch for a BOOT-button Wi-Fi reset
  maintainWiFi();
  checkWifiResetButton();

  // 0. Advance LED timers (non-blocking; the buzzer runs in its own task)
  updateStatusLeds();
  checkSerialCommands();

  // 1-3. Door limit switch, auto-relock and door-left-open alarm
  serviceDoor();

  // 4. Scan for RFID Card Swipe
  checkRfidCard();

  // 5. Scan for Fingerprint Scan
  checkFingerprint();

  // 6. Poll the 4×3 matrix keypad for PIN entry
  checkKeypad();

  // Every task below makes a blocking call that can take up to a few seconds on a
  // slow/cold server - and loop() is single-threaded, so checkKeypad()/checkRfidCard()/
  // checkFingerprint() simply don't run again until whichever call is in flight returns.
  // A keypress landing mid-call feels like the keypad "took long" to register. None of
  // these background syncs are time-critical to the second, so defer (not skip - the
  // interval timestamp is only updated once the call actually runs) all of them while
  // someone is actively mid-scan, so a live PIN/RFID/fingerprint entry never gets stalled
  // by a background poll. Each resumes on the very next loop() pass once the interaction
  // ends (granted, denied, or abandoned for INPUT_ACTIVE_MS), not after waiting a full
  // new interval.
  bool userInteracting = (mfaSessionActive || pinEntryActive) &&
                         millis() - lastInputMs < INPUT_ACTIVE_MS;

  // 7. Handle inbound remote unlock commands from the Laravel backend - can block for up
  // to ~3s waiting on the client socket (see checkRemoteUnlockServer()), so it gets the
  // same userInteracting guard as the HTTP polls below instead of running unconditionally.
  if (!userInteracting) {
    checkRemoteUnlockServer();
  }

  // 8. Periodic device heartbeat (every 30s)
  if (!userInteracting && millis() - lastHeartbeatMs >= HEARTBEAT_INTERVAL_MS) {
    lastHeartbeatMs = millis();
    sendHeartbeat();
    logIfSlow("heartbeat", lastHeartbeatMs);
    esp_task_wdt_reset(); // re-feed in case the call above blocked for a while
  }

  // 9. Periodic settings refresh (every 60s)
  if (!userInteracting && millis() - lastSettingsRefreshMs >= SETTINGS_REFRESH_INTERVAL_MS) {
    lastSettingsRefreshMs = millis();
    fetchServerSettings();
    logIfSlow("settings refresh", lastSettingsRefreshMs);
    esp_task_wdt_reset();
  }

  // 9b. Periodic offline credential cache refresh (every 5 min, while online)
  if (!userInteracting && millis() - lastOfflineSyncMs >= OFFLINE_SYNC_INTERVAL_MS) {
    lastOfflineSyncMs = millis();
    syncOfflineCache();
    logIfSlow("offline cache sync", lastOfflineSyncMs);
    esp_task_wdt_reset();
  }

  // 9c. Periodic offline access-event queue flush (every 45s, while online) - backfills
  // any door unlocks that were granted from the local cache while the server was
  // unreachable, so they still show up in the dashboard once connectivity returns.
  if (!userInteracting && millis() - lastOfflineFlushMs >= OFFLINE_QUEUE_FLUSH_INTERVAL_MS) {
    lastOfflineFlushMs = millis();
    flushOfflineQueue();
    logIfSlow("offline queue flush", lastOfflineFlushMs);
    esp_task_wdt_reset();
  }

  // 10. Poll server for pending enrollment commands (every 3s) - by far the most frequent
  // background call, and so the dominant source of keypad lag before this guard.
  // Only while the server says an enrollment is open for this lock (heartbeat flag).
  // Each poll is a fresh HTTPS request that blocks this loop for ~1.5-2s; polling every
  // 3s around the clock kept the loop blocked ~60% of the time, so most card taps,
  // keypresses and finger scans were never seen.
  static unsigned long lastEnrollPollMs = 0;
  if (!userInteracting && enrollmentSessionOpen && millis() - lastEnrollPollMs >= 3000) {
    lastEnrollPollMs = millis();
    pollEnrollmentCommand();
    logIfSlow("enrollment poll", lastEnrollPollMs);
    esp_task_wdt_reset();
  }

  delay(10); // Short so buzzer note timing stays accurate
}

// Door safety checks. Called from loop() and from inside every blocking enrollment wait,
// which can run for over a minute - without it a door unlocked just before enrollment
// started stayed unlocked (no relock, no ajar alarm) for the whole enrollment.
void serviceDoor() {
  // 1. Monitor the door limit switch - relocks on an open -> close cycle after an unlock
  checkDoorSensor();

  // 1b. Remote lock/unlock from the dashboard
  processRemoteCommand();

  // 2. Nobody went through: relock if the door was never opened after an unlock. Both
  // relock paths are gated by "Auto-Relock Mechanism" - when disabled, the solenoid stays
  // energized until an explicit remote lock command arrives.
  if (autoLockEnabled && isDoorUnlocked && !doorOpenedSinceUnlock &&
      millis() - unlockedAt >= UNOPENED_RELOCK_MS) {
    lockDoor("Door relocked - not opened after unlock");
  }

  // 3. Sound the alarm if the door was left hanging open
  checkDoorAjar();
}

// One pass of housekeeping for a blocking enrollment wait loop.
void enrollmentWaitTick() {
  esp_task_wdt_reset();
  updateStatusLeds();
  serviceDoor();
}

// -------------------------------------------------------------------------------------
// HARDWARE ACCESS CONTROLS
// -------------------------------------------------------------------------------------
void unlockDoor() {
  isDoorUnlocked = true;
  unlockedAt = millis();
  // Already standing open (e.g. remote unlock while propped) - the next close relocks
  doorOpenedSinceUnlock = !doorClosed;

  digitalWrite(RELAY_PIN, RELAY_ENERGIZE); // Energize Solenoid
  digitalWrite(LED_GREEN, HIGH);
  digitalWrite(LED_RED, LOW);
  ledRedActive = false;
  // Also reset keyBlink in case it was set before unlock
  keyBlinkActive = false;

  // Single 1s tone on unlock
  buzzerPlay(SND_DOOR_UNLOCK, NOTE_COUNT(SND_DOOR_UNLOCK), 0, BZ_PRIO_EVENT);

  Serial.println("DOOR UNLOCKED");
}

void lockDoor(const char* remarks) {
  releaseSolenoid();

  // Report the real relock so the dashboard's door status doesn't stay stuck on
  // "unlocked" until the next access attempt.
  sendDoorStatusUpdate("locked", remarks);
}

// Relay + lock state only, no server report - for callers that must re-engage the lock
// before a blocking HTTP call (see checkDoorSensor()).
void releaseSolenoid() {
  isDoorUnlocked = false;
  doorOpenedSinceUnlock = false;
  digitalWrite(RELAY_PIN, RELAY_RELEASE); // De-energize Solenoid
  digitalWrite(LED_GREEN, LOW);
  digitalWrite(LED_RED, LOW);

  // Single 1s tone on lock
  buzzerPlay(SND_DOOR_LOCK, NOTE_COUNT(SND_DOOR_LOCK), 0, BZ_PRIO_EVENT);
  Serial.println("DOOR LOCKED");
}

void denyAccess() {
  digitalWrite(LED_RED, HIGH);
  digitalWrite(LED_GREEN, LOW);
  ledRedActive = true;          // Turned off by noteUserInput() on the next input

  // Beep Error
  buzzerPlay(SND_ACCESS_DENIED, NOTE_COUNT(SND_ACCESS_DENIED), 0, BZ_PRIO_EVENT);

  // A denied attempt ends the attempt - drop any credentials still staged so the next
  // person starts from a clean 0/3 instead of inheriting half of this session.
  resetMfaSession();
  pinBuffer = "";
  pinEntryActive = false;

  Serial.println("ACCESS DENIED");
}

// Call at the top of each input scanner once it has actually read something - a new
// attempt starts, so the previous denial's red LED goes out.
void noteUserInput() {
  lastInputMs = millis();
  if (!ledRedActive) return;
  digitalWrite(LED_RED, LOW);
  ledRedActive = false;
}

// Rejections decided on-device (nothing the server could verify, e.g. a finger with no
// matching template on the sensor) are still reported so they get logged, photographed
// and photographed exactly like a server-side denial.
void reportLocalDenial(const char* reason) {
  Serial.printf("Local denial (%s) - reporting to server...\n", reason);
  sendAccessRequest("local_reject", "entry", currentMfaCardUid, 0, "", reason);
  esp_task_wdt_reset(); // re-feed - the call above can block for up to ACCESS_HTTP_TIMEOUT_MS
}

void updateStatusLeds() {
  // Green blink per keypress (shares the green LED briefly)
  if (keyBlinkActive && (millis() - keyBlinkStart >= KEY_BLINK_MS)) {
    if (!isDoorUnlocked) digitalWrite(LED_GREEN, LOW);
    keyBlinkActive = false;
  }
}

// -------------------------------------------------------------------------------------
// MULTI-FACTOR AUTHENTICATION STATE & HELPER FUNCTIONS
// -------------------------------------------------------------------------------------
void resetMfaSession() {
  currentMfaCardUid  = "";
  currentMfaFingerId = 0;
  currentMfaPin      = "";
  mfaSessionActive   = false;
}

void printMfaStatus() {
  int count = (currentMfaCardUid.length() > 0 ? 1 : 0) +
              (currentMfaFingerId > 0 ? 1 : 0) +
              (currentMfaPin.length() > 0 ? 1 : 0);
  Serial.printf(">>> MFA PROGRESS [%d/3 Required Factors] | RFID: [%s] | Fingerprint: [%s] | PIN: [%s]\n",
    count,
    currentMfaCardUid.length() > 0 ? currentMfaCardUid.c_str() : "WAITING",
    currentMfaFingerId > 0 ? ("ID #" + String(currentMfaFingerId)).c_str() : "WAITING",
    currentMfaPin.length() > 0 ? "****" : "WAITING"
  );
}

void checkMfaCompletion() {
  if (currentMfaCardUid.length() > 0 && currentMfaFingerId > 0 && currentMfaPin.length() > 0) {
    Serial.println(">>> ALL 3 CREDENTIALS COLLECTED (RFID + FP + PIN)! Submitting to server...");
    buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));

    // Send complete multi-factor verification request to backend
    sendAccessRequest("multi_factor", "entry", currentMfaCardUid, currentMfaFingerId, currentMfaPin);
    esp_task_wdt_reset(); // re-feed - the call above can block for up to ACCESS_HTTP_TIMEOUT_MS

    // Reset buffer after submission
    resetMfaSession();
  }
}

// -------------------------------------------------------------------------------------
// SENSOR MONITORING & SCANNING
// -------------------------------------------------------------------------------------
// Checks whether an RFID card is in the RF field, responding to both standard REQA
// and Wake-Up (WUPA) commands to detect previously halted or already-present cards.
bool isRfidCardPresent() {
  if (rfid.PICC_IsNewCardPresent()) {
    return true;
  }
  byte bufferATQA[2];
  byte bufferSize = sizeof(bufferATQA);
  return (rfid.PICC_WakeupA(bufferATQA, &bufferSize) == MFRC522::STATUS_OK);
}

// Reads RFID card serial UID, halts card, and stops crypto
bool readRfidCard(String &cardUidOut) {
  if (!isRfidCardPresent()) {
    return false;
  }
  // PICC_ReadCardSerial() is just PICC_Select() reduced to a bool - call it directly so a
  // card that answers but whose UID can't be read (weak coupling, clone quirks, receiver
  // saturation) is reported instead of looking exactly like "no card at all".
  MFRC522::StatusCode selectStatus = rfid.PICC_Select(&rfid.uid);
  if (selectStatus != MFRC522::STATUS_OK) {
    static unsigned long lastSelectFailLogMs = 0;
    if (millis() - lastSelectFailLogMs > 2000) {
      lastSelectFailLogMs = millis();
      Serial.printf("RFID: card detected but UID read failed (%s) - hold the card flat and still on the reader.\n",
                    (const char*)MFRC522::GetStatusCodeName(selectStatus));
    }
    return false;
  }

  String cardUid = "";
  for (byte i = 0; i < rfid.uid.size; i++) {
    if (rfid.uid.uidByte[i] < 0x10) cardUid += "0";
    cardUid += String(rfid.uid.uidByte[i], HEX);
    if (i < rfid.uid.size - 1) cardUid += " ";
  }
  cardUid.toUpperCase();

  rfid.PICC_HaltA();
  rfid.PCD_StopCrypto1();

  cardUidOut = cardUid;
  return true;
}

void checkRfidCard() {
  String cardUid = "";
  if (!readRfidCard(cardUid)) {
    return;
  }
  noteUserInput();

  // Admin bypass card: skip fingerprint + PIN and verify the card on its own. Any other
  // card carries on through the normal 3-factor flow below.
  if (findBypassUserId(cardUid) > 0) {
    Serial.printf(">>> BYPASS CARD tapped: %s - verifying without fingerprint/PIN...\n", cardUid.c_str());
    buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));
    resetMfaSession();
    sendAccessRequest("rfid_bypass", "entry", cardUid, 0);
    esp_task_wdt_reset(); // re-feed - the call above can block for up to ACCESS_HTTP_TIMEOUT_MS
    return;
  }

  currentMfaCardUid = cardUid;
  mfaSessionActive = true;

  // Chirp + Green LED blink feedback
  digitalWrite(LED_GREEN, HIGH);
  keyBlinkStart = millis();
  keyBlinkActive = true;
  buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));

  Serial.printf("[Factor 1/3] RFID Card Scanned: %s\n", cardUid.c_str());
  printMfaStatus();
  checkMfaCompletion();
}

void checkFingerprint() {
  // After a rejected scan, wait for the finger to be lifted before reading again -
  // otherwise one finger resting on the sensor would be re-scanned and re-reported every
  // loop pass, flooding the access log with the same denial.
  static bool awaitingFingerLift = false;

  uint8_t p = finger.getImage();
  if (awaitingFingerLift) {
    if (p == FINGERPRINT_NOFINGER) awaitingFingerLift = false;
    return;
  }
  if (p != FINGERPRINT_OK) return;
  noteUserInput();

  p = finger.image2Tz();
  if (p != FINGERPRINT_OK) return;

  p = finger.fingerFastSearch();
  if (p == FINGERPRINT_OK) {
    int fingerId = finger.fingerID;
    currentMfaFingerId = fingerId;
    mfaSessionActive = true;

    digitalWrite(LED_GREEN, HIGH);
    keyBlinkStart = millis();
    keyBlinkActive = true;
    buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));

    Serial.printf("[Factor 2/3] Fingerprint Matched: ID #%d (confidence %d)\n", fingerId, finger.confidence);
    printMfaStatus();
    checkMfaCompletion();
  } else {
    // "Failed" and "unassigned" used to be reported identically, which made a genuine
    // sensor/communication fault indistinguishable from a plain no-match. FINGERPRINT_
    // NOTFOUND means the sensor read the finger fine but found no library template close
    // enough to it (bad placement, wrong finger, or a template that's no longer on the
    // sensor) - anything else means the search itself errored (wiring/comms/power fault).
    awaitingFingerLift = true;
    if (p == FINGERPRINT_NOTFOUND) {
      // An unknown finger can never complete the 3-factor session, so without this it
      // would never reach the server at all - no log, no photo.
      Serial.println("Fingerprint scan: no matching template found (bad placement, wrong finger, or template missing from sensor).");
      reportLocalDenial("fingerprint_not_recognized");
    } else {
      // Hardware fault, not a credential attempt - don't log it or count it.
      Serial.printf("Fingerprint scan: sensor search error (code 0x%02X) - check wiring/power, not a credential mismatch.\n", p);
      buzzerPlayNow(SND_ERROR, NOTE_COUNT(SND_ERROR));
    }
  }
}

// -------------------------------------------------------------------------------------
// 4x3 MATRIX KEYPAD SCANNING (PIN Access & Enrollment)
// -------------------------------------------------------------------------------------
// Keypad state-change callback, fired from inside keypad.getKey() (so it also works
// during enrollPinOnKeypad()). A tap on '*' is handled by checkKeypad() as "clear entry";
// holding it past KEYPAD_RESET_HOLD_MS reaches HOLD here and reboots the controller.
void onKeypadEvent(char key) {
  if (key != '*' || keypad.getState() != HOLD) return;

  Serial.println("* held - restarting controller...");
  digitalWrite(RELAY_PIN, RELAY_RELEASE); // make sure the solenoid is released before reset
  buzzerPlayNow(SND_RESTART, NOTE_COUNT(SND_RESTART));
  delay(100);
  ESP.restart();
}

void checkKeypad() {
  char key = keypad.getKey();
  if (!key) return;
  noteUserInput();

  // Key pressed - feedback chirp & LED flash
  digitalWrite(LED_GREEN, HIGH);
  keyBlinkStart = millis();
  keyBlinkActive = true;
  buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));

  pinEntryActive = true;
  mfaSessionActive = true;

  if (key == '#') {
    // Stage PIN into MFA session
    if (pinBuffer.length() >= 4) {
      currentMfaPin = pinBuffer;
      Serial.printf("[Factor 3/3] Keypad PIN Captured (%d digits)\n", currentMfaPin.length()); // never log the PIN itself
      printMfaStatus();
      checkMfaCompletion();
    } else {
      Serial.println("Keypad PIN too short (<4 digits).");
      buzzerPlayNow(SND_DENIED, NOTE_COUNT(SND_DENIED));
    }
    pinBuffer = "";
    pinEntryActive = false;
  } else if (key == '*') {
    // Clear buffer & reset MFA session
    pinBuffer = "";
    pinEntryActive = false;
    resetMfaSession();
    Serial.println("MFA session and PIN cleared by user (*) - hold * to restart.");
    buzzerPlayNow(SND_CLEARED, NOTE_COUNT(SND_CLEARED));
  } else if (pinBuffer.length() < PIN_MAX_LEN) {
    pinBuffer += key;
    Serial.printf("Keypad PIN digit added (%d/%d)\n", pinBuffer.length(), PIN_MAX_LEN);
  }
}

// -------------------------------------------------------------------------------------
// HARDWARE ENROLLMENT ENGINE (PIN Keypad, AS608 Fingerprint, MFRC522 RFID)
// -------------------------------------------------------------------------------------
void pollEnrollmentCommand() {
  if (WiFi.status() != WL_CONNECTED) return;

  WiFiClientSecure tls;
  HTTPClient http;
  // device_id identifies which physical controller is asking, so the server only ever
  // hands back a command from an enrollment session started against this device — not
  // one meant for a different door, once more than one controller is registered.
  String url = String(SERVER_URL) + "/api/esp32/enroll/poll?device_id=" + String(DEVICE_ID);
  beginServerRequest(http, tls, url);
  http.setTimeout(BACKGROUND_HTTP_TIMEOUT_MS);
  http.addHeader("X-Device-Token", DEVICE_API_KEY);
  http.addHeader("Accept", "application/json");

  int code = http.GET();
  if (code == 200) {
    String response = http.getString();
    JsonDocument doc;
    deserializeJson(doc, response);

    const char* status = doc["status"];
    if (String(status) == "command_pending") {
      const char* token = doc["session_token"];
      const char* cmd   = doc["command"];

      Serial.printf(">>> ENROLLMENT COMMAND RECEIVED: [%s] for session [%s]\n", cmd, token);

      if (String(cmd) == "pin") {
        enrollPinOnKeypad(String(token));
      } else if (String(cmd) == "fingerprint") {
        currentFpScanId = String(doc["scan_id"] | "");
        // Slots this enrollment stored but threw away (finger skipped/restarted/cancelled).
        // Wipe them first: otherwise re-scanning that same finger trips the "already
        // enrolled" check until their grace window ends. Never touch a registered slot.
        if (doc["discard_fingerprint_ids"].is<JsonArray>()) {
          std::vector<int> registered = readCachedFingerprintIds(OFFLINE_CACHE_PATH);
          for (int slot : doc["discard_fingerprint_ids"].as<JsonArray>()) {
            bool isRegistered = false;
            for (int r : registered) if (r == slot) { isRegistered = true; break; }
            if (slot <= 0 || slot > 127 || isRegistered) continue;
            Serial.printf("Discarding uncommitted fingerprint slot #%d before scanning.\n", slot);
            deleteFingerprintFromSensor(slot);
            clearPendingEnrollFinger(slot);
          }
        }
        enrollFingerprintOnSensor(String(token));
        currentFpScanId = "";
      } else if (String(cmd) == "rfid") {
        enrollRfidOnSensor(String(token));
      } else if (String(cmd) == "sync_offline" || String(cmd) == "delete_fingerprint") {
        syncOfflineCache();
      }
    }
  }
  http.end();
}

// 1. HARDWARE KEYPAD PIN ENROLLMENT
void enrollPinOnKeypad(String sessionToken) {
  EnrollmentModeScope enrolling;
  Serial.println(">>> KEYPAD PIN ENROLLMENT MODE ACTIVATED - type 4-8 digits, then #");
  buzzerPlayNow(SND_REMOTE, NOTE_COUNT(SND_REMOTE));

  // Start clean: nothing typed for a door attempt may leak into the enrolled PIN.
  pinBuffer = "";
  pinEntryActive = false;
  resetMfaSession();

  String enrolledPin = "";
  unsigned long startMs = millis();
  unsigned long timeoutMs = 45000; // 45 seconds to type PIN on keypad
  int keyCount = 0;

  while (millis() - startMs < timeoutMs) {
    char key = keypad.getKey();
    if (key) {
      keyCount++;
      buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));
      if (key == '#') {
        if (enrolledPin.length() >= 4 && enrolledPin.length() <= 8) {
          Serial.printf("Keypad PIN Captured for enrollment (%d digits)\n", enrolledPin.length());
          buzzerPlayNow(SND_GRANTED, NOTE_COUNT(SND_GRANTED));
          sendEnrollmentResult("pin", sessionToken, "success", enrolledPin, 0);
          return;
        } else {
          Serial.printf("PIN enrollment: # pressed with %d digits - need 4-8. Cleared, type it again.\n", enrolledPin.length());
          buzzerPlayNow(SND_DENIED, NOTE_COUNT(SND_DENIED));
          enrolledPin = "";
        }
      } else if (key == '*') {
        Serial.println("PIN enrollment: cleared (*).");
        enrolledPin = "";
      } else if (enrolledPin.length() < PIN_MAX_LEN) {
        enrolledPin += key;
        Serial.printf("PIN enrollment: digit %d/%d\n", enrolledPin.length(), PIN_MAX_LEN); // count only, never the digits
      }
    }
    enrollmentWaitTick(); // feeds the WDT (this wait outlasts it) and keeps door relock/alarm running
    delay(20);
  }

  // Say which it was - "no keys at all" (nobody typed / keypad fault) and "typed but never
  // pressed #" need different fixes, and both used to show the same message.
  Serial.printf("Keypad PIN enrollment timed out (%d key presses seen).\n", keyCount);
  buzzerPlayNow(SND_ERROR, NOTE_COUNT(SND_ERROR));
  sendEnrollmentResult("pin", sessionToken, "failed", "", 0,
    keyCount == 0
      ? "Timeout: the keypad registered no key presses in 45s."
      : "Timeout: digits were typed but # was never pressed with a 4-8 digit PIN.");
}

// Grace-window bookkeeping for freshly-enrolled slots (see pendingEnrollFingers)
void addPendingEnrollFinger(int id) {
  int pick = 0;
  for (int i = 0; i < PENDING_ENROLL_SLOTS; i++) {
    if (pendingEnrollFingers[i].id == 0 || pendingEnrollFingers[i].id == id) { pick = i; break; }
    if (pendingEnrollFingers[i].ms < pendingEnrollFingers[pick].ms) pick = i; // oldest
  }
  pendingEnrollFingers[pick] = { id, millis() };
}

void clearPendingEnrollFinger(int id) {
  for (int i = 0; i < PENDING_ENROLL_SLOTS; i++) {
    if (pendingEnrollFingers[i].id == id) pendingEnrollFingers[i].id = 0;
  }
}

bool inPendingEnrollGrace(int id) {
  for (int i = 0; i < PENDING_ENROLL_SLOTS; i++) {
    if (pendingEnrollFingers[i].id == id &&
        millis() - pendingEnrollFingers[i].ms < FINGERPRINT_ENROLL_GRACE_MS) return true;
  }
  return false;
}

// 2. HARDWARE FINGERPRINT ENROLLMENT (AS608 / R503)
void enrollFingerprintOnSensor(String sessionToken) {
  EnrollmentModeScope enrolling;
  Serial.println(">>> FINGERPRINT ENROLLMENT MODE ACTIVATED");
  buzzerPlayNow(SND_REMOTE, NOTE_COUNT(SND_REMOTE));

  // Find next available slot ID (1-127): empty on the sensor AND not registered to anyone
  // in the DB. A slot can be empty on the sensor yet still registered (sensor wiped or
  // replaced) - storing a new person's finger there would make it authenticate as the
  // slot's registered owner.
  std::vector<int> registeredIds = readCachedFingerprintIds(OFFLINE_CACHE_PATH);
  auto isRegistered = [&registeredIds](int slot) {
    for (int r : registeredIds) if (r == slot) return true;
    return false;
  };
  int id = 1;
  while (id <= 127 && (isRegistered(id) || finger.loadModel(id) == FINGERPRINT_OK)) {
    id++;
    esp_task_wdt_reset(); // up to 127 sensor round-trips
  }
  if (id > 127) {
    sendEnrollmentResult("fingerprint", sessionToken, "failed", "", 0, "Sensor full (127 slots).");
    return;
  }

  Serial.printf("Target Fingerprint ID slot: #%d\n", id);

  // Step 1: First scan
  int p = -1;
  unsigned long startMs = millis();
  while (p != FINGERPRINT_OK && (millis() - startMs < 30000)) {
    p = finger.getImage();
    enrollmentWaitTick(); // feeds the WDT + door checks during the 30s wait
    delay(100);
  }
  if (p != FINGERPRINT_OK) {
    sendEnrollmentResult("fingerprint", sessionToken, "failed", "", 0, "Timeout waiting for finger.");
    return;
  }

  p = finger.image2Tz(1);
  if (p != FINGERPRINT_OK) {
    sendEnrollmentResult("fingerprint", sessionToken, "failed", "", 0, "Image conversion failed.");
    return;
  }

  // Refuse a finger that's already enrolled. With two templates of the same finger on
  // the sensor, a scan matches whichever scores higher - it could identify as the other
  // slot's user. (fingerFastSearch searches the char buffer image2Tz(1) just filled.)
  if (finger.fingerFastSearch() == FINGERPRINT_OK) {
    int existingId = finger.fingerID;
    Serial.printf("Finger already enrolled in slot #%d - rejecting.\n", existingId);
    buzzerPlayNow(SND_ERROR, NOTE_COUNT(SND_ERROR));
    sendEnrollmentResult("fingerprint", sessionToken, "failed", "", 0,
      "This finger is already enrolled (sensor slot #" + String(existingId) + "). Use a different finger or remove the existing record first.");
    return;
  }

  buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));
  Serial.println("Remove finger...");
  for (int i = 0; i < 20; i++) { enrollmentWaitTick(); delay(100); } // 2s to lift the finger

  p = 0;
  startMs = millis();
  while (p != FINGERPRINT_NOFINGER && (millis() - startMs < 10000)) {
    p = finger.getImage();
    enrollmentWaitTick();
    delay(100);
  }

  // Step 2: Second scan
  Serial.println("Place same finger again...");
  buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));
  p = -1;
  startMs = millis();
  while (p != FINGERPRINT_OK && (millis() - startMs < 30000)) {
    p = finger.getImage();
    enrollmentWaitTick(); // feeds the WDT + door checks during the 30s wait
    delay(100);
  }
  if (p != FINGERPRINT_OK) {
    sendEnrollmentResult("fingerprint", sessionToken, "failed", "", 0, "Timeout on second scan.");
    return;
  }

  p = finger.image2Tz(2);
  if (p != FINGERPRINT_OK) {
    sendEnrollmentResult("fingerprint", sessionToken, "failed", "", 0, "Second image conversion failed.");
    return;
  }

  // Step 3: Create and Store model
  p = finger.createModel();
  if (p != FINGERPRINT_OK) {
    sendEnrollmentResult("fingerprint", sessionToken, "failed", "", 0, "Fingerprint templates do not match.");
    return;
  }

  p = finger.storeModel(id);
  if (p == FINGERPRINT_OK) {
    Serial.printf("Fingerprint stored successfully in slot #%d!\n", id);
    buzzerPlayNow(SND_GRANTED, NOTE_COUNT(SND_GRANTED));
    // Exempt this slot from the orphan-sensor-scan purge until the DB commit (end of the
    // enrollment wizard) has had a chance to make it show up as active - see declaration.
    addPendingEnrollFinger(id);
    int code = sendEnrollmentResult("fingerprint", sessionToken, "success", "", id);
    if (code != 200) {
      // Server didn't accept it (slot conflict, expired session) or never heard about it
      // - either way no DB row will ever point at this template, so don't leave a live
      // template sitting on the sensor. The wizard retries with a fresh scan.
      Serial.printf("Fingerprint result not accepted (HTTP %d) - removing template from slot #%d.\n", code, id);
      deleteFingerprintFromSensor(id);
      clearPendingEnrollFinger(id);
    }
  } else {
    sendEnrollmentResult("fingerprint", sessionToken, "failed", "", 0, "Failed to store fingerprint model.");
  }
}

// 3. HARDWARE RFID CARD ENROLLMENT (MFRC522)
void enrollRfidOnSensor(String sessionToken) {
  EnrollmentModeScope enrolling;
  Serial.println(">>> RFID CARD ENROLLMENT MODE ACTIVATED");
  buzzerPlayNow(SND_REMOTE, NOTE_COUNT(SND_REMOTE));

  // Re-initialize PCD and boost antenna gain to maximum (48dB)
  rfid.PCD_Init();
  rfid.PCD_SetAntennaGain(MFRC522::RxGain_max);

  unsigned long startMs = millis();
  while (millis() - startMs < 45000) {
    String cardUid = "";
    if (readRfidCard(cardUid)) {
      Serial.printf("RFID Card Scanned for Enrollment: %s\n", cardUid.c_str());
      buzzerPlayNow(SND_GRANTED, NOTE_COUNT(SND_GRANTED));

      sendEnrollmentResult("rfid", sessionToken, "success", cardUid, 0);
      return;
    }
    enrollmentWaitTick(); // feeds the WDT + door checks during the 45s wait
    delay(50);
  }

  Serial.println("RFID card enrollment timed out.");
  buzzerPlayNow(SND_ERROR, NOTE_COUNT(SND_ERROR));
  sendEnrollmentResult("rfid", sessionToken, "failed", "", 0, "Timeout: No RFID card tapped.");
}

// Helper: POST enrollment result back to Laravel API
// (default for errMsg lives on the prototype above only - repeating it here is illegal
// in C++, a default argument may be specified in exactly one of the two.)
// Returns the HTTP status (negative = transport error / no Wi-Fi).
int sendEnrollmentResult(String type, String token, String status, String valueStr, int valueInt, String errMsg) {
  if (WiFi.status() != WL_CONNECTED) return -1;

  WiFiClientSecure tls;
  HTTPClient http;
  String endpoint = "/api/esp32/enroll/" + type + "/result";
  String url = String(SERVER_URL) + endpoint;

  beginServerRequest(http, tls, url);
  http.setTimeout(HTTP_TIMEOUT_MS);
  http.addHeader("X-Device-Token", DEVICE_API_KEY);
  http.addHeader("Accept", "application/json");
  http.addHeader("Content-Type", "application/json");

  JsonDocument doc;
  doc["session_token"] = token;
  doc["status"]        = status;
  if (type == "pin")         doc["pin"]            = valueStr;
  if (type == "rfid")        doc["rfid_uid"]       = valueStr;
  if (type == "fingerprint") doc["fingerprint_id"] = valueInt;
  if (type == "fingerprint" && currentFpScanId.length() > 0) doc["scan_id"] = currentFpScanId;
  if (errMsg.length() > 0)   doc["message"]        = errMsg;

  String jsonPayload;
  serializeJson(doc, jsonPayload);

  int httpCode = http.POST(jsonPayload);
  Serial.printf("Enrollment result [%s] sent to server (HTTP %d)\n", type.c_str(), httpCode);
  http.end();
  return httpCode;
}


void checkDoorSensor() {
  bool closedNow = digitalRead(LIMIT_SWITCH_PIN) == LIMIT_SWITCH_CLOSED_LEVEL;

  // Non-blocking debounce - the reading must stay stable for DOOR_DEBOUNCE_MS
  if (closedNow != rawDoorClosed) {
    rawDoorClosed = closedNow;
    doorChangeTimer = millis();
    return;
  }
  if (closedNow == doorClosed) return;
  if (millis() - doorChangeTimer < DOOR_DEBOUNCE_MS) return;

  doorClosed = closedNow;

  if (!doorClosed) {
    doorOpenedAt = millis();
    if (isDoorUnlocked) doorOpenedSinceUnlock = true;
    Serial.println(isDoorUnlocked ? "Door State: OPENED" : "Door State: OPENED while lock engaged");
    // Opened with the solenoid NOT energized = someone left from inside (handle / exit),
    // a mechanical override, or a forced entry. Worth telling apart in the history.
    sendDoorStatusUpdate("opened", isDoorUnlocked
      ? "Door limit switch released - door opened"
      : "Door opened while the lock was engaged (exit from inside, override, or forced)");
  } else {
    time_t closedAt = currentEpoch();
    long openSeconds = doorOpenedAt ? (long)((millis() - doorOpenedAt) / 1000) : -1;
    doorOpenedAt = 0;
    if (doorAjarAlarmActive) {
      doorAjarAlarmActive = false;
      buzzerStop(); // Silence the door-left-open alarm
      Serial.println("Door Ajar Alarm Cleared.");
    }
    Serial.printf("Door State: CLOSED (open %lds)\n", openSeconds);

    // Person went through and the door swung shut - re-engage the solenoid now, BEFORE
    // the reports below: each can block up to HTTP_TIMEOUT_MS, and relocking after them
    // left the door shut but unlocked for that long on a slow server.
    bool relock = autoLockEnabled && isDoorUnlocked && doorOpenedSinceUnlock;
    if (relock) releaseSolenoid();

    sendDoorStatusUpdate("closed", "Door limit switch pressed - door closed", closedAt, openSeconds);
    if (relock) sendDoorStatusUpdate("locked", "Door relocked after it was closed", closedAt);
  }
}

// Door held open past DOOR_AJAR_ALARM_MS: continuous buzzer until the limit switch sees
// it close (checkDoorSensor() silences it), and a "LEFT OPEN" alert on the dashboard.
void checkDoorAjar() {
  if (doorClosed) return;                        // Door closed - nothing to do
  if (doorAjarAlarmActive) return;               // Already sounding
  if (doorOpenedAt == 0) return;
  if (millis() - doorOpenedAt < DOOR_AJAR_ALARM_MS) return;

  doorAjarAlarmActive = true;
  Serial.println("ALARM: Door left open!");

  // Alarm priority - scan chirps can't cut it short. The buzzer task keeps it sounding
  // through the blocking status report below.
  buzzerPlay(SND_AJAR, NOTE_COUNT(SND_AJAR), -1, BZ_PRIO_ALARM);
  sendDoorStatusUpdate("left_open", "Door left open beyond allowed time - buzzer alarm active");
}

// -------------------------------------------------------------------------------------
// REMOTE UNLOCK BACK-CHANNEL (inbound HTTP from Laravel server)
// -------------------------------------------------------------------------------------
// Laravel POSTs to http://<ESP32_IP>:8080/unlock to physically fire the solenoid.
// The request must carry X-Device-Token: DEVICE_API_KEY, otherwise it gets a 401.

// Constant-time comparison, so response timing doesn't leak how much of a guessed
// token was correct.
bool tokenMatches(const String& given, const char* expected) {
  size_t expectedLen = strlen(expected);
  if (given.length() != expectedLen) return false;
  uint8_t diff = 0;
  for (size_t i = 0; i < expectedLen; i++) diff |= (uint8_t)given[i] ^ (uint8_t)expected[i];
  return diff == 0;
}

void checkRemoteUnlockServer() {
  WiFiClient client = unlockServer.available();
  if (!client) return;

  unsigned long clientTimeout = millis() + 2000;
  while (!client.available() && millis() < clientTimeout) delay(1);

  if (!client.available()) {
    client.stop();
    return;
  }

  // Read the HTTP request line
  String requestLine = client.readStringUntil('\n');
  requestLine.trim();
  Serial.print("Remote unlock request: ");
  Serial.println(requestLine);

  // Wait for headers instead of stopping at the first lull in the TCP stream - headers
  // split across segments used to be cut short, dropping everything after the split.
  String headerLine;
  String deviceToken = "";
  int contentLength = 0;
  unsigned long headerTimeout = millis() + 1000;
  while (client.connected() && millis() < headerTimeout) {
    if (!client.available()) {
      delay(1);
      continue;
    }
    headerLine = client.readStringUntil('\n');
    headerLine.trim();
    if (headerLine.length() == 0) break; // blank line = end of headers

    int colon = headerLine.indexOf(':');
    if (colon <= 0) continue;
    String name = headerLine.substring(0, colon);
    String value = headerLine.substring(colon + 1);
    name.toLowerCase();
    value.trim();
    if (name == "content-length") contentLength = value.toInt();
    else if (name == "x-device-token") deviceToken = value;
  }

  // Read JSON body
  String body = "";
  unsigned long bodyTimeout = millis() + 1000;
  while ((int)body.length() < contentLength && millis() < bodyTimeout) {
    if (client.available()) body += (char)client.read();
  }

  bool isUnlockRequest = requestLine.startsWith("POST /unlock");
  bool isLockRequest   = requestLine.startsWith("POST /lock");
  String httpResponse;

  // Anyone on the LAN can reach this port - only the server, which holds the device
  // key, may fire the solenoid.
  if (!tokenMatches(deviceToken, DEVICE_API_KEY)) {
    Serial.println("Remote request rejected - missing/invalid X-Device-Token.");
    client.print("HTTP/1.1 401 Unauthorized\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
                 "{\"status\":\"error\",\"message\":\"Unauthorized\"}");
    delay(10);
    client.stop();
    return;
  }

  if (isUnlockRequest) {
    unlockDoor();
    buzzerPlay(SND_REMOTE, NOTE_COUNT(SND_REMOTE), 0, BZ_PRIO_EVENT);
    Serial.println("Remote unlock executed - relocks when the door closes");
    httpResponse = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
                   "{\"status\":\"unlocked\"}";
  } else if (isLockRequest) {
    lockDoor("Remote lock command executed");
    buzzerPlay(SND_REMOTE, NOTE_COUNT(SND_REMOTE), 0, BZ_PRIO_EVENT);
    Serial.println("Remote lock executed");
    httpResponse = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
                   "{\"status\":\"locked\"}";
  } else {
    httpResponse = "HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
                   "{\"status\":\"error\",\"message\":\"Unknown command\"}";
  }

  client.print(httpResponse);
  delay(10);
  client.stop();
}

// -------------------------------------------------------------------------------------
// LIVE REMOTE COMMANDS (GET /api/commands/wait)
// -------------------------------------------------------------------------------------
// The server can't reach the lock behind a router, so the lock keeps a request open and the
// server answers it the moment someone clicks Unlock. It runs in its own task on the other
// core, so waiting never slows down card, keypad or fingerprint scanning, and it keeps one
// TLS connection open instead of a ~1s handshake per request. The 30s heartbeat still
// delivers commands if this channel is down.
void remoteCommandTask(void*) {
  WiFiClientSecure tls;
  WiFiClient plain; // local dev server over http
  HTTPClient http;
  http.setReuse(true);

  bool secure = String(SERVER_URL).startsWith("https://");
  String ackId = "";     // done, not confirmed to the server yet
  String queuedId = "";  // last command handed to loop()
  int lastCode = 0;

  for (;;) {
    if (WiFi.status() != WL_CONNECTED) {
      vTaskDelay(pdMS_TO_TICKS(500));
      continue;
    }

    String url = String(SERVER_URL) + "/api/commands/wait?device_id=" + String(DEVICE_ID) +
                 "&wait=" + String(REMOTE_WAIT_S);
    if (ackId.length() > 0) url += "&ack=" + ackId;

    if (secure) {
      tls.setInsecure();
      tls.setHandshakeTimeout(TLS_HANDSHAKE_TIMEOUT_S);
      http.begin(tls, url);
    } else {
      http.begin(plain, url);
    }
    http.setConnectTimeout(5000);
    http.setTimeout(REMOTE_WAIT_TIMEOUT_MS);
    http.addHeader("X-Device-Token", DEVICE_API_KEY);
    http.addHeader("Accept", "application/json");

    int code = http.GET();
    String response = code > 0 ? http.getString() : "";
    http.end(); // keeps the connection open for the next request

    if (code != lastCode) { // log changes only - this runs around the clock
      if (code == 200) Serial.printf("Live remote commands: connected (free heap %u, lowest %u).\n",
                                     (unsigned)ESP.getFreeHeap(), (unsigned)ESP.getMinFreeHeap());
      else Serial.printf("Live remote commands: HTTP %d - using the 30s heartbeat until it recovers.\n", code);
      lastCode = code;
    }
    if (code != 200) {
      vTaskDelay(pdMS_TO_TICKS(code == 404 ? REMOTE_UNSUPPORTED_RETRY_MS : REMOTE_RETRY_MS));
      continue;
    }
    ackId = "";

    JsonDocument doc;
    if (deserializeJson(doc, response)) {
      vTaskDelay(pdMS_TO_TICKS(REMOTE_RETRY_MS));
      continue;
    }
    String name = doc["command"] | "";
    String id   = doc["command_id"] | "";
    if (id.length() == 0 || (name != "unlock" && name != "lock")) continue;

    // The same command comes back until it's confirmed - loop() must only get it once
    if (id != queuedId) {
      RemoteCommand command = {};
      strlcpy(command.id, id.c_str(), sizeof(command.id));
      command.unlock = name == "unlock";
      RemoteCommand stale;
      while (xQueueReceive(remoteDoneQueue, &stale, 0) == pdTRUE) {}
      xQueueOverwrite(remoteCommandQueue, &command); // a newer command replaces an unstarted one
      queuedId = id;
    }
    RemoteCommand done;
    if (xQueueReceive(remoteDoneQueue, &done, pdMS_TO_TICKS(10000)) == pdTRUE) {
      ackId = done.id;
    } else {
      // loop() is still busy, or did it but the confirmation got lost: confirm nothing we
      // aren't sure of, and don't hammer the server while it keeps offering the command
      vTaskDelay(pdMS_TO_TICKS(1000));
    }
  }
}

void startRemoteCommandTask() {
  remoteCommandQueue = xQueueCreate(1, sizeof(RemoteCommand));
  remoteDoneQueue    = xQueueCreate(1, sizeof(RemoteCommand));
  if (!remoteCommandQueue || !remoteDoneQueue ||
      xTaskCreatePinnedToCore(remoteCommandTask, "remote", 10240, nullptr, 1, nullptr, 0) != pdPASS) {
    Serial.println("WARNING: live remote commands unavailable (out of memory) - using the 30s heartbeat.");
  }
}

// Runs a command received by remoteCommandTask(). Called often from loop().
void processRemoteCommand() {
  RemoteCommand command;
  if (!remoteCommandQueue || xQueueReceive(remoteCommandQueue, &command, 0) != pdTRUE) return;

  bool alreadyDone = lastRemoteCommandId == command.id; // the heartbeat delivered it first
  lastRemoteCommandId = command.id;

  if (!alreadyDone && command.unlock) {
    Serial.println(">>> LIVE REMOTE UNLOCK COMMAND RECEIVED!");
    unlockDoor();
  } else if (!alreadyDone) {
    Serial.println(">>> LIVE REMOTE LOCK COMMAND RECEIVED!");
    releaseSolenoid();
  }
  xQueueOverwrite(remoteDoneQueue, &command); // confirm before the slower report below
  if (!alreadyDone && !command.unlock) sendDoorStatusUpdate("locked", "Door locked by remote command");
}

// -------------------------------------------------------------------------------------
// CAMERA CAPTURE TRIGGER
// Direct Wi-Fi call to the ESP32-CAM's own local IP (learned from the "camera_ip" field
// of the /api/access response, itself sourced from the camera's own heartbeat) - replaces
// the old UART-wire trigger so the two boards don't need to be physically wired together.
// -------------------------------------------------------------------------------------
void triggerCameraCapture(String cameraIp, int accessLogId) {
  if (cameraIp.length() == 0) {
    Serial.println("Camera capture skipped: camera IP unknown (camera offline?)");
    return;
  }

  HTTPClient http;
  String url = "http://" + cameraIp + "/capture";
  http.begin(url);
  // Bound the TCP connect too: setTimeout() only covers the read, so a stale/offline
  // camera IP waited out the ~5s default connect timeout - and a granted user stood at
  // the door for all of it, since the unlock waits for this call.
  http.setConnectTimeout(CAMERA_CAPTURE_HTTP_TIMEOUT_MS);
  http.setTimeout(CAMERA_CAPTURE_HTTP_TIMEOUT_MS);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Device-Token", DEVICE_API_KEY); // the CAM rejects unauthenticated triggers

  String payload = "{\"access_log_id\":" + String(accessLogId) + "}";
  int httpCode = http.POST(payload);
  Serial.printf("Camera capture trigger -> %s : HTTP %d\n", url.c_str(), httpCode);
  http.end();
}

// -------------------------------------------------------------------------------------
// REST API COMMUNICATIONS
// -------------------------------------------------------------------------------------
// Starts a request to the TRILOCK server with a bounded TLS handshake, and feeds the
// watchdog so each call gets the full window. `tls` must be declared before `http` in the
// caller, so it outlives it. The certificate is NOT verified (same as the plain
// http.begin(url) this replaced).
bool beginServerRequest(HTTPClient& http, WiFiClientSecure& tls, const String& url) {
  esp_task_wdt_reset();
  if (!url.startsWith("https://")) return http.begin(url); // local dev server
  tls.setInsecure();
  tls.setHandshakeTimeout(TLS_HANDSHAKE_TIMEOUT_S);
  return http.begin(tls, url);
}

void sendAccessRequest(String method, String accessType, String cardUid, int fingerprintId, String pinCode, const char* denialReason) {
  int httpResponseCode = -1;
  String response;

  // Only attempt the network round-trip if WiFi is actually up - skip straight to the
  // offline fallback below rather than waiting out an HTTP timeout with no link at all.
  if (WiFi.status() == WL_CONNECTED) {
    WiFiClientSecure tls;
    HTTPClient http;
    String url = String(SERVER_URL) + "/api/access";
    beginServerRequest(http, tls, url);
    // Bound the TCP connect as well as the read, so a dead link / unreachable server
    // drops to the offline cache below quickly instead of waiting out the core default.
    http.setConnectTimeout(ACCESS_HTTP_TIMEOUT_MS);
    http.setTimeout(ACCESS_HTTP_TIMEOUT_MS);
    http.addHeader("X-Device-Token", DEVICE_API_KEY);
    http.addHeader("Accept", "application/json");
    http.addHeader("Content-Type", "application/json");

    JsonDocument doc;
    doc["auth_method"] = method;
    doc["access_type"] = accessType;
    if (cardUid.length() > 0) doc["card_uid"] = cardUid;
    if (fingerprintId > 0) doc["fingerprint_id"] = fingerprintId;
    if (pinCode.length() > 0) doc["pin_code"] = pinCode;
    if (denialReason) doc["denial_reason"] = denialReason;
    doc["device_id"] = DEVICE_ID;

    String jsonPayload;
    serializeJson(doc, jsonPayload);

    httpResponseCode = http.POST(jsonPayload);
    if (httpResponseCode > 0) response = http.getString();
    http.end();

    esp_task_wdt_reset(); // the camera trigger / offline check below get a fresh window

    // Only an explicit granted / denied / locked_out is a decision about this person.
    // Anything else - 5xx while Render spins up, a throttle 429, a 401/403 because the
    // device key was changed on the server, a proxy's HTML page - says nothing about their
    // credentials, so use the offline cache (same factors required) instead of denying
    // everyone. A 429 lockout does carry "locked_out", so offline can't bypass it.
    if (httpResponseCode > 0) {
      JsonDocument probe;
      String verdict;
      if (!deserializeJson(probe, response)) verdict = probe["status"] | "";
      if (verdict != "granted" && verdict != "denied" && verdict != "locked_out") {
        Serial.printf("No access decision from server (HTTP %d) - treating as unreachable.%s\n", httpResponseCode,
                      httpResponseCode == 401 ? " Check DEVICE_API_KEY matches the server." : "");
        httpResponseCode = -1;
      }
    }
  }

  if (httpResponseCode > 0) {
    JsonDocument responseDoc;
    deserializeJson(responseDoc, response);

    const char* status = responseDoc["status"];
    String cameraIp = responseDoc["camera_ip"] | "";
    if (String(status) == "granted") {
      int accessLogId = responseDoc["access_log_id"] | 0;

      // 1. Trigger ESP32-CAM to capture photo BEFORE unlocking the door - gated by both
      // "ESP32-CAM Snapshot" (master switch) and "Record Entry Captures" (specifically
      // photographing successful/granted entries, which some sites disable for privacy
      // while still always capturing denied/security attempts below).
      if (cameraEnabled && captureEntryEnabled) {
        triggerCameraCapture(cameraIp, accessLogId);
        Serial.println(">>> CAMERA CAPTURE TRIGGERED (BEFORE DOOR UNLOCK) <<<");

        // Brief delay to allow camera capture of the person before solenoid opens
        delay(400);
      }

      // 2. Unlock Solenoid Door
      unlockDoor();
    } else {
      int accessLogId = responseDoc["access_log_id"] | 0;
      const char* reason = responseDoc["reason"] | "unknown";
      Serial.printf("Server denied access: %s (HTTP %d)\n", reason, httpResponseCode);

      // Feedback first - the capture trigger below can block for up to 2s, and the person
      // shouldn't wait on it to hear they were denied.
      denyAccess();

      // Denied/security captures only respect the master switch - not "Record Entry
      // Captures", which only concerns successful entries.
      if (cameraEnabled && accessLogId > 0) {
        triggerCameraCapture(cameraIp, accessLogId);
      }
    }
    return;
  }

  // ---------------------------------------------------------------------------------
  // OFFLINE FALLBACK - WiFi down, or the server didn't respond. Ordinary cards need the
  // full RFID+fingerprint+PIN combo offline too (see checkMfaCompletion()); only a card
  // on the admin's synced bypass list unlocks on its own, exactly as it would online.
  // ---------------------------------------------------------------------------------
  Serial.println(WiFi.status() == WL_CONNECTED
    ? "Server unreachable - checking offline credential cache..."
    : "WiFi disconnected - checking offline credential cache...");

  int offlineUserId = 0;
  if (method == "rfid_bypass" && (offlineUserId = findBypassUserId(cardUid)) > 0) {
    Serial.println(">>> OFFLINE BYPASS ACCESS GRANTED (card on synced bypass list) <<<");
    buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));
    unlockDoor();
    queueOfflineAccessEvent(offlineUserId, cardUid, 0, nullptr, "rfid_bypass");
  } else if (method == "multi_factor" && attemptOfflineUnlock(cardUid, fingerprintId, pinCode, offlineUserId)) {
    Serial.println(">>> OFFLINE ACCESS GRANTED (matched local cache) <<<");
    buzzerPlayNow(SND_SCAN, NOTE_COUNT(SND_SCAN));
    unlockDoor();
    // No live server round-trip happened, so this event never reached the dashboard and
    // no CAPTURE was sent (no access_log_id to attach a photo to). Queue it for backfill
    // sync so it still shows up once the server is reachable again.
    queueOfflineAccessEvent(offlineUserId, cardUid, fingerprintId, nullptr);
  } else {
    Serial.println("OFFLINE ACCESS DENIED - no matching cached credential set.");
    denyAccess();
    // Played last so it overrides the denial tone - a connectivity fault should sound
    // audibly different from a rejected card.
    buzzerPlay(SND_ERROR, NOTE_COUNT(SND_ERROR), 0, BZ_PRIO_EVENT);

    // Failed attempts during an outage used to vanish without a trace - backfill them
    // like grants so the dashboard shows what happened at the door while offline.
    queueOfflineAccessEvent(0, cardUid, fingerprintId, denialReason ? denialReason : "offline_no_match");
  }
}

// Pulls the RFID+fingerprint+PIN combo list down from /api/offline-sync and caches it
// verbatim to flash. Streamed straight to the file - the payload can be tens of KB for
// a large user base, too much to hold in RAM as a String on top of the JSON doc used to
// read it back later.
void syncOfflineCache() {
  if (WiFi.status() != WL_CONNECTED) return;

  // Snapshot which fingerprint IDs are currently trusted BEFORE we overwrite the cache -
  // this is the only way to tell which ones just got revoked (user/credential deleted
  // from the dashboard) once the fresh list comes back.
  std::vector<int> oldFingerprintIds = readCachedFingerprintIds(OFFLINE_CACHE_PATH);

  WiFiClientSecure tls;
  HTTPClient http;
  String url = String(SERVER_URL) + "/api/offline-sync";
  beginServerRequest(http, tls, url);
  http.setTimeout(BACKGROUND_HTTP_TIMEOUT_MS);
  http.addHeader("X-Device-Token", DEVICE_API_KEY);
  http.addHeader("Accept", "application/json");

  int code = http.GET();
  if (code != 200) {
    Serial.printf("Offline cache sync failed (HTTP %d), keeping previous cache.\n", code);
    http.end();
    return;
  }

  // Download into a temp file and only swap it in once it parses. Writing straight over
  // the live cache meant a download cut short (timeout, Wi-Fi drop) left a corrupt cache,
  // which broke offline unlock AND made the purge below see an empty active list and
  // delete every template on the sensor.
  File f = LittleFS.open(OFFLINE_CACHE_TMP_PATH, "w");
  if (!f) {
    Serial.println("Failed to open offline cache temp file for writing.");
    http.end();
    return;
  }
  int written = http.writeToStream(&f);
  f.close();
  http.end();
  esp_task_wdt_reset();

  bool parsedOk = false;
  std::vector<int> newFingerprintIds;
  if (written > 0) newFingerprintIds = readCachedFingerprintIds(OFFLINE_CACHE_TMP_PATH, &parsedOk);
  if (!parsedOk) {
    Serial.printf("Offline cache download incomplete/invalid (%d bytes), keeping previous cache.\n", written);
    LittleFS.remove(OFFLINE_CACHE_TMP_PATH);
    return;
  }

  if (!LittleFS.rename(OFFLINE_CACHE_TMP_PATH, OFFLINE_CACHE_PATH)) {
    // Some FS versions won't rename over an existing file
    LittleFS.remove(OFFLINE_CACHE_PATH);
    if (!LittleFS.rename(OFFLINE_CACHE_TMP_PATH, OFFLINE_CACHE_PATH)) {
      Serial.println("Failed to replace offline cache file, keeping previous cache.");
      LittleFS.remove(OFFLINE_CACHE_TMP_PATH);
      return;
    }
  }
  Serial.println("Offline credential cache synced to flash.");
  loadBypassCards();

  // An empty active list is far more likely a server-side glitch than every user being
  // revoked at once - never let it wipe the sensor. Individual deletions still arrive
  // via the heartbeat's deleted_fingerprint_ids.
  if (newFingerprintIds.empty()) {
    Serial.println("Server reported no active fingerprints - skipping sensor purge as a safety measure.");
    return;
  }
  purgeRevokedFingerprints(oldFingerprintIds, newFingerprintIds);
}

// Deletes a specific fingerprint template model from the AS608 optical sensor flash memory
void deleteFingerprintFromSensor(int fingerprintId) {
  if (fingerprintId <= 0) return;
  uint8_t result = finger.deleteModel(fingerprintId);
  if (result == FINGERPRINT_OK) {
    Serial.printf("Fingerprint slot #%d successfully deleted from AS608 sensor.\n", fingerprintId);
  } else {
    Serial.printf("Fingerprint slot #%d delete skipped or not found on sensor (code %d).\n", fingerprintId, result);
  }
}

// Reads both "active_fingerprint_ids" (all valid system fingerprints) and "data" entries out of offline-sync JSON.
// parsedOk (optional) is set true only if the file parsed and has the expected shape - an
// empty result alone can't tell "no fingerprints" apart from "unreadable file".
std::vector<int> readCachedFingerprintIds(const char* path, bool* parsedOk) {
  std::vector<int> ids;
  if (parsedOk) *parsedOk = false;
  if (!LittleFS.exists(path)) return ids;

  File f = LittleFS.open(path, "r");
  if (!f) return ids;

  JsonDocument doc;
  DeserializationError err = deserializeJson(doc, f);
  f.close();
  if (err || !doc["data"].is<JsonArray>()) return ids;
  if (parsedOk) *parsedOk = true;

  if (doc["active_fingerprint_ids"].is<JsonArray>()) {
    JsonArray activeIds = doc["active_fingerprint_ids"].as<JsonArray>();
    for (int fp : activeIds) {
      if (fp > 0) ids.push_back(fp);
    }
  }

  auto addId = [&ids](int fp) {
    if (fp <= 0) return;
    for (int existing : ids) if (existing == fp) return;
    ids.push_back(fp);
  };

  JsonArray entries = doc["data"].as<JsonArray>();
  for (JsonObject entry : entries) {
    addId(entry["fingerprint_id"] | 0);
    if (entry["fingerprint_ids"].is<JsonArray>()) {
      for (int fp : entry["fingerprint_ids"].as<JsonArray>()) addId(fp);
    }
  }
  return ids;
}

// A user (or just their fingerprint credential) deleted from the dashboard drops out of
// GET /api/offline-sync on the next resync. Purges revoked models from the AS608 sensor.
void purgeRevokedFingerprints(const std::vector<int>& oldIds, const std::vector<int>& activeServerIds) {
  // Once a pending enrollment's slot shows up as active, its grace exemption is no
  // longer needed - clear it so a genuine future revocation of that same slot isn't
  // permanently protected.
  for (int n : activeServerIds) clearPendingEnrollFinger(n);

  // 1. Check all previously cached IDs against the active server list
  for (int id : oldIds) {
    bool stillActive = false;
    for (int n : activeServerIds) {
      if (n == id) { stillActive = true; break; }
    }
    if (!stillActive) {
      deleteFingerprintFromSensor(id);
    }
  }

  // 2. Hardware scan: check sensor slots (1 to 127). If a slot is loaded but not in activeServerIds, delete it.
  for (int slot = 1; slot <= 127; slot++) {
    esp_task_wdt_reset(); // 127 sensor round-trips can add up to several seconds
    bool isActive = false;
    for (int n : activeServerIds) {
      if (n == slot) { isActive = true; break; }
    }
    // Skip a just-enrolled slot still inside its grace window - the DB commit for it
    // (end of the multi-step enrollment wizard) may not have landed yet, and this sweep
    // can't otherwise tell "never-synced-yet" apart from "genuinely revoked."
    bool inEnrollGrace = inPendingEnrollGrace(slot);
    if (!isActive && !inEnrollGrace) {
      if (finger.loadModel(slot) == FINGERPRINT_OK) {
        Serial.printf("Found orphan/deleted fingerprint slot #%d on sensor - purging...\n", slot);
        deleteFingerprintFromSensor(slot);
      }
    }
  }
}

// Reloads the bypass card list from the offline cache file into RAM. Only the
// "bypass_cards" array is parsed (JSON filter), so this stays cheap on a large cache.
// Leaves the current list alone if the file can't be read.
void loadBypassCards() {
  if (!LittleFS.exists(OFFLINE_CACHE_PATH)) return;
  File f = LittleFS.open(OFFLINE_CACHE_PATH, "r");
  if (!f) return;

  JsonDocument filter;
  filter["bypass_cards"][0]["card_uid"] = true;
  filter["bypass_cards"][0]["user_id"]  = true;

  JsonDocument doc;
  DeserializationError err = deserializeJson(doc, f, DeserializationOption::Filter(filter));
  f.close();
  if (err) {
    Serial.println("Bypass card list unreadable - keeping previous list.");
    return;
  }

  bypassCards.clear();
  for (JsonObject entry : doc["bypass_cards"].as<JsonArray>()) {
    const char* uid = entry["card_uid"] | "";
    int userId      = entry["user_id"] | 0;
    if (strlen(uid) > 0 && userId > 0) bypassCards.push_back({String(uid), userId});
  }
  Serial.printf("Bypass card list loaded: %u card(s).\n", (unsigned)bypassCards.size());
}

// User ID of the bypass card with this UID, or 0 if it isn't a bypass card.
int findBypassUserId(const String& cardUid) {
  for (const BypassCard& card : bypassCards) {
    if (cardUid.equalsIgnoreCase(card.uid)) return card.userId;
  }
  return 0;
}

// Checks a collected RFID+fingerprint+PIN combo against the cached offline credential
// list. All three must be present and match the same synced entry - never a partial
// (single-factor) match, matching the server's online multi_factor rule. Each user has
// two enrolled fingers ("fingerprint_ids"); either one satisfies the fingerprint factor.
bool attemptOfflineUnlock(String cardUid, int fingerprintId, String pinCode, int &matchedUserId) {
  matchedUserId = 0;
  if (cardUid.length() == 0 || fingerprintId <= 0 || pinCode.length() == 0) return false;

  if (!LittleFS.exists(OFFLINE_CACHE_PATH)) {
    Serial.println("No offline credential cache on this device yet (never synced while online).");
    return false;
  }

  File f = LittleFS.open(OFFLINE_CACHE_PATH, "r");
  if (!f) return false;

  JsonDocument doc;
  DeserializationError err = deserializeJson(doc, f);
  f.close();
  if (err) {
    Serial.println("Offline cache file is corrupt/unreadable.");
    return false;
  }

  String pinHashHex = sha256Hex(pinCode + OFFLINE_PIN_SALT);

  JsonArray entries = doc["data"].as<JsonArray>();
  for (JsonObject entry : entries) {
    const char* eCardUid  = entry["card_uid"] | "";
    const char* ePinHash  = entry["pin_offline_hash"] | "";

    // Older caches (synced before two-finger enrollment) carry only "fingerprint_id"
    bool fingerMatches = (fingerprintId == (entry["fingerprint_id"] | 0));
    if (!fingerMatches && entry["fingerprint_ids"].is<JsonArray>()) {
      for (int eFinger : entry["fingerprint_ids"].as<JsonArray>()) {
        if (eFinger == fingerprintId) { fingerMatches = true; break; }
      }
    }

    if (cardUid.equalsIgnoreCase(eCardUid) &&
        fingerMatches &&
        pinHashHex.equalsIgnoreCase(ePinHash)) {
      matchedUserId = entry["user_id"] | 0;
      return true;
    }
  }
  return false;
}

// Appends one offline-granted access event to the backfill queue (JSON Lines - one
// compact object per line, so appending never needs to parse/rewrite the whole file).
// Silently drops the event once OFFLINE_QUEUE_MAX_ENTRIES is reached rather than growing
// flash usage unboundedly if the device stays offline for a long stretch.
// denialReason: nullptr = granted; otherwise the event is a denied attempt.
void queueOfflineAccessEvent(int userId, String cardUid, int fingerprintId, const char* denialReason, const char* authMethod) {
  int queuedCount = 0;
  if (offlineQueuePending) {
    File countFile = LittleFS.open(OFFLINE_QUEUE_PATH, "r");
    if (countFile) {
      while (countFile.available()) {
        if (countFile.readStringUntil('\n').length() > 0) queuedCount++;
      }
      countFile.close();
    }
  }

  // Denials stop short of the cap, keeping the last slots for grants - otherwise someone
  // spamming bad attempts during an outage could crowd real entries out of the audit trail.
  int cap = denialReason ? OFFLINE_QUEUE_MAX_ENTRIES - OFFLINE_QUEUE_GRANT_RESERVE : OFFLINE_QUEUE_MAX_ENTRIES;
  if (queuedCount >= cap) {
    Serial.println("Offline access queue full - dropping event (will not appear on dashboard).");
    return;
  }

  File f = LittleFS.open(OFFLINE_QUEUE_PATH, "a");
  if (!f) {
    Serial.println("Failed to open offline access queue for append!");
    return;
  }

  JsonDocument doc;
  doc["user_id"] = userId;
  doc["card_uid"] = cardUid;
  doc["fingerprint_id"] = fingerprintId;
  // When the door actually opened - otherwise the dashboard shows the time the event
  // was backfilled, which can be hours later. 0 if NTP hasn't synced since boot.
  doc["occurred_at"] = (long)currentEpoch();
  if (denialReason) doc["denial_reason"] = denialReason;
  if (authMethod) doc["auth_method"] = authMethod; // e.g. "rfid_bypass"; absent = full 3-factor
  serializeJson(doc, f);
  f.println();
  f.close();
  offlineQueuePending = true;

  Serial.printf("Queued offline access event for backfill sync (user_id=%d).\n", userId);
}

// Flushes the offline access-event queue to POST /api/access/offline-log. Processes
// entries front-to-back and stops at the first failure, rewriting the queue file to keep
// only what's left unsent - so a mid-flush disconnect doesn't lose or duplicate events.
void flushOfflineQueue() {
  if (!offlineQueuePending) return; // nothing queued - skip touching LittleFS at all
  if (WiFi.status() != WL_CONNECTED) return;

  File f = LittleFS.open(OFFLINE_QUEUE_PATH, "r");
  if (!f) { offlineQueuePending = false; return; } // file vanished unexpectedly - resync the flag

  std::vector<String> lines;
  while (f.available()) {
    String line = f.readStringUntil('\n');
    line.trim();
    if (line.length() > 0) lines.push_back(line);
  }
  f.close();

  if (lines.empty()) {
    LittleFS.remove(OFFLINE_QUEUE_PATH);
    offlineQueuePending = false;
    return;
  }

  size_t sentCount = 0;
  size_t batchEnd = std::min(lines.size(), (size_t)OFFLINE_QUEUE_FLUSH_BATCH);
  for (; sentCount < batchEnd; sentCount++) {
    esp_task_wdt_reset();
    processRemoteCommand(); // a batch takes several seconds - don't keep a remote unlock waiting
    JsonDocument doc;
    if (deserializeJson(doc, lines[sentCount])) continue; // corrupt line - skip, don't block the rest

    WiFiClientSecure tls;
    HTTPClient http;
    beginServerRequest(http, tls, String(SERVER_URL) + "/api/access/offline-log");
    http.setConnectTimeout(BACKGROUND_HTTP_TIMEOUT_MS);
    http.setTimeout(BACKGROUND_HTTP_TIMEOUT_MS);
    http.addHeader("X-Device-Token", DEVICE_API_KEY);
    http.addHeader("Accept", "application/json");
    http.addHeader("Content-Type", "application/json");

    JsonDocument payload;
    payload["device_id"] = DEVICE_ID;
    int queuedUserId = doc["user_id"] | 0;
    if (queuedUserId > 0) payload["user_id"] = queuedUserId; // denials have no matched user
    payload["card_uid"] = doc["card_uid"] | "";
    payload["fingerprint_id"] = doc["fingerprint_id"] | 0;
    long occurredAt = doc["occurred_at"] | 0L;
    if (occurredAt > 0) payload["occurred_at"] = occurredAt;
    const char* queuedDenial = doc["denial_reason"] | (const char*)nullptr;
    if (queuedDenial) payload["denial_reason"] = queuedDenial;
    const char* queuedMethod = doc["auth_method"] | (const char*)nullptr;
    if (queuedMethod) payload["auth_method"] = queuedMethod;

    String jsonPayload;
    serializeJson(payload, jsonPayload);

    int code = http.POST(jsonPayload);
    http.end();

    // 422 = the server examined this entry and will never accept it (e.g. the user was
    // deleted) - drop it instead of blocking the whole queue forever. Every other failure
    // (401/403 after a key change, 404, 429, 5xx) isn't about the entry: keep it and retry,
    // or a wrong key would erase the offline audit trail.
    if (code == 422) {
      Serial.printf("Offline queue: dropping entry %u - rejected by server (HTTP %d).\n", (unsigned)sentCount, code);
      continue;
    }
    if (code != 200) {
      Serial.printf("Offline queue flush stopped: entry %u failed (HTTP %d). Will retry next cycle.\n", (unsigned)sentCount, code);
      break; // stop here - keep this entry and everything after it queued for next time
    }
  }

  if (sentCount == 0) return; // nothing sent, nothing to rewrite

  if (sentCount >= lines.size()) {
    LittleFS.remove(OFFLINE_QUEUE_PATH);
    offlineQueuePending = false;
    Serial.println("Offline access queue fully synced to server.");
    return;
  }

  File out = LittleFS.open(OFFLINE_QUEUE_PATH, "w");
  if (!out) return;
  offlineQueuePending = true; // still has unsent entries
  for (size_t i = sentCount; i < lines.size(); i++) {
    out.println(lines[i]);
  }
  out.close();
  Serial.printf("Offline access queue: synced %u, %u still pending.\n", (unsigned)sentCount, (unsigned)(lines.size() - sentCount));
}

// Unix time from SNTP, or 0 if the clock hasn't been set since boot (it starts at 1970).
time_t currentEpoch() {
  time_t now = time(nullptr);
  return now > 1700000000 ? now : 0; // anything before Nov 2023 = not synced yet
}

// SHA-256 of `input`, lowercase hex - must match Laravel's hash('sha256', $pin.$salt).
String sha256Hex(String input) {
  unsigned char hash[32];
  mbedtls_md_context_t ctx;
  mbedtls_md_init(&ctx);
  mbedtls_md_setup(&ctx, mbedtls_md_info_from_type(MBEDTLS_MD_SHA256), 0);
  mbedtls_md_starts(&ctx);
  mbedtls_md_update(&ctx, (const unsigned char*)input.c_str(), input.length());
  mbedtls_md_finish(&ctx, hash);
  mbedtls_md_free(&ctx);

  String hex = "";
  for (int i = 0; i < 32; i++) {
    if (hash[i] < 0x10) hex += "0";
    hex += String(hash[i], HEX);
  }
  hex.toLowerCase();
  return hex;
}

void fetchServerSettings() {
  if (WiFi.status() != WL_CONNECTED) return;

  WiFiClientSecure tls;
  HTTPClient http;
  String url = String(SERVER_URL) + "/api/settings";
  beginServerRequest(http, tls, url);
  http.setTimeout(BACKGROUND_HTTP_TIMEOUT_MS);
  http.addHeader("X-Device-Token", DEVICE_API_KEY);
  http.addHeader("Accept", "application/json");

  int httpResponseCode = http.GET();
  if (httpResponseCode == 200) {
    String response = http.getString();
    JsonDocument doc;
    // An unparseable 200 (e.g. a proxy's HTML error page) would otherwise read every
    // field as missing and silently reset all settings to their "| true" defaults.
    if (deserializeJson(doc, response) || !doc["data"].is<JsonObject>()) {
      Serial.println("Settings response unreadable, keeping previous values.");
      http.end();
      return;
    }

    bool buzzerEnabled = doc["data"]["buzzer_enabled"] | true;
    buzzerSetMuted(!buzzerEnabled);
    Serial.print("Buzzer: ");
    Serial.println(buzzerEnabled ? "ENABLED" : "MUTED");

    autoLockEnabled     = doc["data"]["auto_lock"] | true;
    cameraEnabled       = doc["data"]["camera_enabled"] | true;
    captureEntryEnabled = doc["data"]["capture_entry"] | true;
    Serial.printf("Auto-lock: %s | Camera: %s | Capture entries: %s\n",
      autoLockEnabled ? "ON" : "OFF",
      cameraEnabled ? "ON" : "OFF",
      captureEntryEnabled ? "ON" : "OFF");
  } else {
    Serial.printf("Settings fetch failed (HTTP %d), keeping previous values.\n", httpResponseCode);
  }
  http.end();
}

// The lock's actual state, sent with every door event and heartbeat - the server shows
// this as the live door status (door_logs is only the history).
void addDoorSnapshot(JsonDocument& doc) {
  doc["door_closed"] = doorClosed;
  doc["lock"]        = isDoorUnlocked ? "unlocked" : "locked";
  doc["ajar_alarm"]  = doorAjarAlarmActive;
}

// `at` = when it happened (device epoch, default now) - the server logs that rather than
// when the report arrived. `openSeconds` = how long the door was open, sent with 'closed'.
void sendDoorStatusUpdate(String status, String remarks, time_t at, long openSeconds) {
  // 'opened'/'closed' come from the door limit switch (checkDoorSensor()),
  // 'left_open' from the ajar alarm (checkDoorAjar()), 'locked' from the solenoid
  // re-engaging (lockDoor()). Was previously hardcoded to only 'opened'/'closed', which
  // silently dropped every "left_open" alarm call below - it never reached the server.
  if (status != "opened" && status != "closed" && status != "left_open" && status != "locked") return;

  if (WiFi.status() != WL_CONNECTED) return;

  WiFiClientSecure tls;
  HTTPClient http;
  String url = String(SERVER_URL) + "/api/door-status";
  beginServerRequest(http, tls, url);
  http.setTimeout(HTTP_TIMEOUT_MS);
  http.addHeader("X-Device-Token", DEVICE_API_KEY);
  http.addHeader("Accept", "application/json");
  http.addHeader("Content-Type", "application/json");

  JsonDocument doc;
  doc["status"]    = status;
  doc["remarks"]   = remarks;
  doc["device_id"] = DEVICE_ID;
  doc["occurred_at"] = (long)(at ? at : currentEpoch()); // 0 = no NTP time yet, server uses its own
  if (openSeconds >= 0) doc["open_seconds"] = openSeconds;
  addDoorSnapshot(doc);

  String jsonPayload;
  serializeJson(doc, jsonPayload);
  // Can block up to HTTP_TIMEOUT_MS, and a door close sends two reports back to back
  // ("closed" then "locked") - feed the watchdog so a slow server can't reboot the lock.
  esp_task_wdt_reset();
  http.POST(jsonPayload);
  esp_task_wdt_reset();
  http.end();
}

// -------------------------------------------------------------------------------------
// DEVICE HEARTBEAT
// -------------------------------------------------------------------------------------
void sendHeartbeat() {
  if (WiFi.status() != WL_CONNECTED) return;

  WiFiClientSecure tls;
  HTTPClient http;
  String url = String(SERVER_URL) + "/api/heartbeat";
  beginServerRequest(http, tls, url);
  http.setTimeout(BACKGROUND_HTTP_TIMEOUT_MS);
  http.addHeader("X-Device-Token", DEVICE_API_KEY);
  http.addHeader("Accept", "application/json");
  http.addHeader("Content-Type", "application/json");

  JsonDocument doc;
  doc["device_id"] = DEVICE_ID;
  doc["ip_address"] = WiFi.localIP().toString();
  // Every 30s: the server's live door status self-corrects even if a door event was
  // lost (sendDoorStatusUpdate() drops events while Wi-Fi is down).
  addDoorSnapshot(doc);

  String jsonPayload;
  serializeJson(doc, jsonPayload);

  int code = http.POST(jsonPayload);
  if (code == 200) {
    String response = http.getString();
    JsonDocument respDoc;
    deserializeJson(respDoc, response);

    if (!respDoc["enrollment_active"].isNull()) {
      bool open = respDoc["enrollment_active"].as<bool>();
      if (open != enrollmentSessionOpen) {
        Serial.println(open ? "Enrollment session open - polling for enrollment commands."
                            : "No enrollment session - enrollment polling paused.");
      }
      enrollmentSessionOpen = open;
    }

    const char* pendingCmd = respDoc["pending_command"];
    // Fallback path for door commands - skip one that already arrived through the live channel
    const char* commandId = respDoc["command_id"] | "";
    if (pendingCmd && strlen(commandId) > 0 && (String(pendingCmd) == "unlock" || String(pendingCmd) == "lock")) {
      if (lastRemoteCommandId == commandId) pendingCmd = nullptr;
      else lastRemoteCommandId = commandId;
    }
    if (pendingCmd && String(pendingCmd) == "unlock") {
      Serial.println(">>> CLOUD REMOTE UNLOCK COMMAND RECEIVED!");
      unlockDoor();
      buzzerPlay(SND_REMOTE, NOTE_COUNT(SND_REMOTE), 0, BZ_PRIO_EVENT);
    } else if (pendingCmd && String(pendingCmd) == "lock") {
      Serial.println(">>> CLOUD REMOTE LOCK COMMAND RECEIVED!");
      lockDoor("Door locked by remote command");
    } else if (pendingCmd && (String(pendingCmd) == "sync_offline" || String(pendingCmd) == "delete_fingerprint")) {
      Serial.println(">>> CLOUD SYNC/DELETE CREDENTIAL COMMAND RECEIVED!");
      if (respDoc["deleted_fingerprint_ids"].is<JsonArray>()) {
        JsonArray delArr = respDoc["deleted_fingerprint_ids"].as<JsonArray>();
        for (int delId : delArr) {
          deleteFingerprintFromSensor(delId);
        }
      }
      if (respDoc["fingerprint_id"].is<int>()) {
        int delId = respDoc["fingerprint_id"] | 0;
        deleteFingerprintFromSensor(delId);
      }
      syncOfflineCache();
      fetchServerSettings();
    }
    Serial.println("Heartbeat synchronized with Cloud Server (HTTP 200)");
  } else if (code > 0) {
    Serial.printf("Heartbeat sent (HTTP %d)\n", code);
  } else {
    Serial.printf("Heartbeat failed (HTTP %d)\n", code);
  }
  http.end();
}

// -------------------------------------------------------------------------------------
// WI-FI CONNECTION
// -------------------------------------------------------------------------------------
void connectWiFi() {
  wm.setConnectTimeout(WIFI_CONNECT_TIMEOUT_S);
  wm.setSaveConnectTimeout(WIFI_SAVE_CONNECT_TIMEOUT_S);
  // Non-blocking: autoConnect() returns right after opening the AP and maintainWiFi()
  // services the portal via wm.process(), so the door stays usable during setup.
  wm.setConfigPortalBlocking(false);
  wm.setAPCallback([](WiFiManager* mgr) {
    Serial.printf("Wi-Fi setup portal open - join AP \"%s\" and browse to %s\n",
                  mgr->getConfigPortalSSID().c_str(), WiFi.softAPIP().toString().c_str());
    buzzerPlayNow(SND_REMOTE, NOTE_COUNT(SND_REMOTE));
  });

  char apName[24];
  snprintf(apName, sizeof(apName), "TRILOCK-Lock-%04X", (uint16_t)(ESP.getEfuseMac() >> 32));

  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);

  // Always open the portal when the connect fails. Disabling it whenever *any* SSID was
  // in NVS meant stale credentials (e.g. left over from an older sketch that called
  // WiFi.begin() with a compiled-in network) hid the setup AP permanently. With no saved
  // network the portal stays up until configured; with one, it closes after
  // WIFI_PORTAL_TIMEOUT_S and maintainWiFi() goes back to retrying the saved network.
  bool haveSavedNetwork = wm.getWiFiIsSaved();
  wm.setConfigPortalTimeout(haveSavedNetwork ? WIFI_PORTAL_TIMEOUT_S : 0);
  if (haveSavedNetwork) {
    Serial.printf("Connecting to saved Wi-Fi network \"%s\"...\n", wm.getWiFiSSID(true).c_str());
  } else {
    Serial.println("No saved Wi-Fi network - opening setup portal...");
  }

  if (wm.autoConnect(apName, WIFI_PORTAL_PASSWORD)) {
    Serial.printf("Wi-Fi Connected to %s\n", WiFi.SSID().c_str());
    Serial.print("IP Address: ");
    Serial.println(WiFi.localIP());
    buzzerPlayNow(SND_WIFI_OK, NOTE_COUNT(SND_WIFI_OK));
  } else {
    Serial.println("Wi-Fi not connected - running offline while the setup portal is open.");
    buzzerPlayNow(SND_WIFI_FAIL, NOTE_COUNT(SND_WIFI_FAIL));
  }
}

// Services the non-blocking setup portal, then does a background reconnect using the
// credentials saved by the portal - never reopens the portal from loop(), so a router
// outage can't take the lock offline (or trip the watchdog).
void maintainWiFi() {
  static unsigned long lastRetryMs = 0;

  if (wm.getConfigPortalActive()) {
    // process() handles the portal pages, the save-and-connect, and the portal timeout.
    // Skip WiFi.reconnect() meanwhile: STA connect attempts hop channels, which drops
    // phones off the setup AP and makes the portal's network scan come back empty.
    wm.process();
    if (wm.getConfigPortalActive()) return;
    lastRetryMs = millis();
  }


  static bool wasConnected = WiFi.status() == WL_CONNECTED;
  bool connected = WiFi.status() == WL_CONNECTED;

  if (connected != wasConnected) {
    wasConnected = connected;
    if (connected) {
      Serial.print("Wi-Fi reconnected - IP Address: ");
      Serial.println(WiFi.localIP());
      buzzerPlay(SND_WIFI_OK, NOTE_COUNT(SND_WIFI_OK), 0, BZ_PRIO_INFO);
    } else {
      Serial.println("Wi-Fi connection lost - retrying in the background.");
      buzzerPlay(SND_WIFI_FAIL, NOTE_COUNT(SND_WIFI_FAIL), 0, BZ_PRIO_INFO);
    }
  }

  if (!connected && millis() - lastRetryMs >= WIFI_RETRY_INTERVAL_MS) {
    lastRetryMs = millis();
    WiFi.reconnect();
  }
}

// Hold BOOT (GPIO0) for WIFI_RESET_HOLD_MS to erase the saved network and reboot into
// the setup portal - the on-site way to move the lock to a new Wi-Fi network.
void checkWifiResetButton() {
  static unsigned long pressedSinceMs = 0;
  if (digitalRead(WIFI_RESET_BUTTON_PIN) == HIGH) {
    pressedSinceMs = 0;
    return;
  }
  if (pressedSinceMs == 0) {
    pressedSinceMs = millis();
  } else if (millis() - pressedSinceMs >= WIFI_RESET_HOLD_MS) {
    Serial.println("BOOT held - erasing saved Wi-Fi credentials and rebooting into setup portal...");
    buzzerPlayNow(SND_ERROR, NOTE_COUNT(SND_ERROR));
    wm.resetSettings();
    delay(200);
    ESP.restart();
  }
}
