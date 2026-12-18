#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <PubSubClient.h>
#include <ArduinoJson.h>
#include <HX711.h>
#include <VL53L1X.h>
#include <Wire.h>
#include <SPI.h>
#include <MFRC522.h>
#include <time.h>
#include <atomic>
#include "Sensores.h"
#include "Ordenes.h"
#include "secrets.h"

HX711 scale;
VL53L1X tof;
WiFiClientSecure tls;
PubSubClient mqtt(tls);
constexpr char statusTopic[] = "chitito/device01/status";
constexpr char commandTopic[] = "chitito/device01/command";
constexpr char resultTopic[] = "chitito/device01/result";
constexpr int GATE_SETUP_BUTTON = 0;
constexpr int GATE_CENTER_ANGLE = 90;
constexpr int FOOD_CLOSED_ANGLE = 30, FOOD_OPEN_ANGLE = 150;
constexpr uint32_t FOOD_OPEN_MS = 2000, FOOD_CLOSE_SIGNAL_MS = 1000;
constexpr uint32_t GATE_SETUP_HOLD_MS = 3000, GATE_SETUP_WINDOW_MS = 5 * 60 * 1000;
std::atomic<uint32_t> session{0};
struct Packet {
  char text[1024];
};
QueueHandle_t commands, reports, telemetry;

enum Mode { IDLE, SERVING_FOOD, CLOSING, CALIBRATING, ERROR };
Mode mode = IDLE;
bool armed = false, servingStopped = false, fine = false, timedFood = false;
bool armedWithButton = false;
uint32_t gateSetupDeadline = 0;
uint32_t deadline = 0, closedAt = 0, lastProgress = 0, motionEpoch = 0;
Orders orders;
uint64_t commandId = 0, enrollmentId = 0;
uint32_t enrollmentDeadline = 0, enrollmentSession = 0;
float initial = 0, target = 0, progress = 0;
const char *failure = nullptr;
MFRC522 rfid(RFID_SS, RFID_RST);
bool readerReady = false;
int jogPosition = -1;
struct Observation {
  char uid[21] = {};
  uint32_t seen = 0;
};
Observation observations[4];
uint32_t crowdedAt = 0;
bool crowded = false;

void outputPacket(JsonDocument &doc, QueueHandle_t queue, bool overwrite = false) {
  Packet packet{};
  if (measureJson(doc) >= sizeof packet.text)
    return;
  serializeJson(doc, packet.text, sizeof packet.text);
  if (overwrite)
    xQueueOverwrite(queue, &packet);
  else
    xQueueSend(queue, &packet, 0);
}
void reply(uint64_t id, const char *state, const char *error = nullptr, float amount = NAN,
           const char *uid = nullptr) {
  if (!id)
    return;
  JsonDocument doc;
  doc["id"] = id;
  doc["state"] = state;
  if (error)
    doc["error"] = error;
  if (isfinite(amount))
    doc["amount"] = amount;
  if (uid)
    doc["uid"] = uid;
  outputPacket(doc, reports);
}
void receive(char *topic, byte *data, unsigned int length) {
  if (strcmp(topic, commandTopic) || length >= sizeof(Packet::text))
    return;
  Packet packet{};
  memcpy(packet.text, data, length);
  xQueueSend(commands, &packet, 0);
}
void network(void *) {
  uint32_t attempt = 0, beat = 0;
  Packet pending{}, snapshot{};
  bool hasPending = false;
  for (;;) {
    if (!mqtt.connected()) {
      session = 0;
      if (WiFi.isConnected() && time(nullptr) > 1700000000 && millis() - attempt >= 5000) {
        attempt = millis();
        if (mqtt.connect("device01", MQTT_USER, MQTT_PASSWORD, statusTopic, 1, true, "offline")) {
          uint32_t token = esp_random();
          if (mqtt.subscribe(commandTopic, 1))
            session = token ? token : 1;
          mqtt.publish(statusTopic, "online", true);
        }
      }
    }
    if (mqtt.connected()) {
      mqtt.loop();
      if (!hasPending)
        hasPending = xQueueReceive(reports, &pending, 0) == pdTRUE;
      if (hasPending && mqtt.publish(resultTopic, pending.text, false))
        hasPending = false;
      if (millis() - beat >= 2000 && xQueueReceive(telemetry, &snapshot, 0) == pdTRUE) {
        beat = millis();
        mqtt.publish("chitito/device01/telemetry", snapshot.text, false);
      }
    }
    vTaskDelay(pdMS_TO_TICKS(10));
  }
}
bool angle(int pin, int degrees) {
  if (!ledcReadFreq(pin) && !ledcAttach(pin, 50, 16))
    return false;
  return ledcWrite(pin, map(degrees, 0, 180, 3277, 6554));
}
bool reached(uint32_t at) { return int32_t(millis() - at) >= 0; }

bool servingEnabled() { return !armed && !servingStopped; }
bool readyToServe() { return servingEnabled() && validFood(cfg.food); }

void leaveGateSetup() {
  armed = false;
  armedWithButton = false;
  jogPosition = -1;
}

void pollGateSetupButton(uint32_t now) {
  static bool seenReleased = false, pressed = false;
  static uint32_t pressedAt = 0;
  if (armedWithButton && reached(gateSetupDeadline))
    leaveGateSetup();

  if (digitalRead(GATE_SETUP_BUTTON) == LOW) {
    if (seenReleased && !pressed) {
      pressed = true;
      pressedAt = now;
    }
    return;
  }

  seenReleased = true;
  if (!pressed)
    return;
  pressed = false;
  if (now - pressedAt < GATE_SETUP_HOLD_MS || (mode != IDLE && mode != ERROR))
    return;
  if (armed) {
    leaveGateSetup();
    servingStopped = false;
    return;
  }
  if (!session.load())
    return;
  mode = IDLE;
  servingStopped = true;
  armed = armedWithButton = true;
  gateSetupDeadline = now + GATE_SETUP_WINDOW_MS;
  jogPosition = GATE_CENTER_ANGLE;
}

void releaseServo() {
  ledcDetach(FOOD);
  pinMode(FOOD, OUTPUT);
  digitalWrite(FOOD, LOW);
}

void closeGate(const char *why) {
  failure = why;
  const int closed = timedFood && !validFood(cfg.food) ? FOOD_CLOSED_ANGLE : cfg.food.closed;
  if (!angle(FOOD, closed))
    failure = "servo_output";
  closedAt = millis();
  mode = CLOSING;
}

void tickActuators() {
  const uint32_t now = millis();
  if (mode == CALIBRATING && (!armed || !session.load() || reached(deadline))) {
    releaseServo();
    reply(commandId, armed && session.load() ? "done" : "failed",
          armed && session.load() ? nullptr : "stopped");
    commandId = 0;
    mode = IDLE;
  }
  if (mode == SERVING_FOOD) {
    if (servingStopped || !session.load()) {
      closeGate("food_interlock");
    } else if (timedFood && reached(deadline)) {
      closeGate(nullptr);
    } else if (!timedFood) {
      const float weight = grams();
      const auto &servo = cfg.food;
      if (!isfinite(weight) || weight < initial - servo.tolerance || reached(deadline)) {
        closeGate("food_interlock");
        return;
      }
      const float added = weight - initial;
      if (added >= target - servo.tolerance)
        closeGate(nullptr);
      else if (added > progress + max(1.0f, cfg.zero)) {
        progress = added;
        lastProgress = now;
      } else if (now - lastProgress >= servo.noFlow)
        closeGate("no_food_flow");
      if (mode == SERVING_FOOD && !fine && servo.fineAt > 0 && target - added <= servo.fineAt) {
        fine = true;
        if (!angle(FOOD, servo.fine))
          closeGate("servo_output");
      }
    }
  }
  if (mode != CLOSING)
    return;
  const uint32_t closeSignal = timedFood && !validFood(cfg.food) ? FOOD_CLOSE_SIGNAL_MS : cfg.food.travel;
  const uint32_t sinceClose = millis() - closedAt;
  if (sinceClose < closeSignal)
    return;
  const float end = grams();
  float actual = NAN;
  if (timedFood) {
    if (isfinite(initial) && isfinite(end) && stableWeight() && end >= initial)
      actual = end - initial;
  } else if (!isfinite(end) || !stableWeight()) {
    if (sinceClose < closeSignal + 1200)
      return;
    if (!failure)
      failure = "unstable_final_weight";
  } else {
    actual = max(0.f, end - initial);
    if (!failure && abs(actual - target) > cfg.food.tolerance)
      failure = "outside_tolerance";
  }
  releaseServo();
  reply(commandId, failure ? "failed" : "done", failure, actual);
  commandId = 0;
  mode = failure ? ERROR : IDLE;
  if (failure)
    armed = false;
}

void scanTags() {
  static uint32_t lastPoll = 0;
  const uint32_t now = millis();
  if (enrollmentId && (reached(enrollmentDeadline) || session.load() != enrollmentSession)) {
    reply(enrollmentId, "failed", "rfid_timeout");
    enrollmentId = 0;
  }
  if (now - lastPoll < 125)
    return;
  lastPoll = now;
  const byte readerVersion = rfid.PCD_ReadRegister(MFRC522::VersionReg);
  readerReady = readerVersion != 0 && readerVersion != 0xff;
  if (!readerReady)
    return;
  byte response[2], length = sizeof response;
  const auto wake = rfid.PICC_WakeupA(response, &length);
  if (wake == MFRC522::STATUS_COLLISION) {
    crowded = true;
    crowdedAt = now;
    if (enrollmentId) {
      reply(enrollmentId, "rejected", "multiple_tags");
      enrollmentId = 0;
    }
    return;
  }
  if (wake != MFRC522::STATUS_OK || !rfid.PICC_ReadCardSerial())
    return;
  char uid[21] = {};
  const byte len = rfid.uid.size;
  if (len == 4 || len == 7 || len == 10) {
    for (byte i = 0; i < len; i++)
      snprintf(uid + 2 * i, 3, "%02X", rfid.uid.uidByte[i]);
    if (enrollmentId) {
      reply(enrollmentId, "done", nullptr, NAN, uid);
      enrollmentId = 0;
    } else {
      Observation *slot = nullptr;
      for (auto &o : observations)
        if (strcmp(o.uid, uid) == 0)
          slot = &o;
      if (!slot) {
        for (auto &o : observations)
          if (!o.uid[0] || now - o.seen > 2800) {
            slot = &o;
            break;
          }
      }
      if (slot) {
        strcpy(slot->uid, uid);
        slot->seen = now;
      } else {
        crowded = true;
        crowdedAt = now;
      }
    }
  }
  rfid.PICC_HaltA();
  rfid.PCD_StopCrypto1();
}

bool tagNearPlate() {
  const uint32_t now = millis();
  if (crowded && now - crowdedAt <= 2800)
    return true;
  for (const auto &o : observations)
    if (o.uid[0] && now - o.seen <= 2800)
      return true;
  return false;
}

void dispatch(JsonObjectConst order, bool local) {
  uint64_t id = 0;
  if (!local) {
    if (!order["protocol"].is<int>() || order["protocol"].as<int>() != 4) return;
    if (!order["id"].is<uint64_t>() || !order["session"].is<uint32_t>() ||
        !order["expires"].is<int64_t>())
      return;
    id = order["id"].as<uint64_t>();
    auto status = orders.check(session.load(), order["session"].as<uint32_t>(), id, time(nullptr),
                               order["expires"].as<int64_t>());
    if (status == OrderStatus::ignore)
      return;
    if (status == OrderStatus::expired) {
      reply(id, "rejected", "expired");
      return;
    }
  }
  String type = order["type"] | "";
  if (local && type == "stop") {
    leaveGateSetup();
    servingStopped = true;
    tickActuators();
    return;
  }
  if (local && (type == "arm" || type == "reset") && (mode == IDLE || mode == ERROR)) {
    leaveGateSetup();
    armed = type == "arm";
    if (!armed)
      servingStopped = false;
    mode = IDLE;
    return;
  }
  if (mode != IDLE) {
    reply(id, "rejected", "busy");
    return;
  }
  JsonObjectConst p = order["params"].as<JsonObjectConst>();
  auto num = [p](const char *key) { return p[key].is<float>() ? p[key].as<float>() : NAN; };
  float value = num("value");
  if (type == "rfid_enroll") {
    if (local || !readerReady || enrollmentId || !p["seconds"].is<int>() ||
        !between(num("seconds"), 5, 120)) {
      reply(id, "rejected", "rfid_unavailable");
      return;
    }
    enrollmentId = id;
    enrollmentSession = session.load();
    enrollmentDeadline = millis() + uint32_t(num("seconds") * 1000);
    reply(id, "running");
    return;
  }
  if (enrollmentId) {
    reply(id, "rejected", "busy");
    return;
  }
  if (type == "gate_origin" && local && armed && p["value"].is<int>() && between(value, 0, 180)) {
    jogPosition = int(value);
    return;
  }
  const bool absoluteGatePosition = type == "gate_position";
  if (type == "gate_jog" || absoluteGatePosition) {
    const float position = absoluteGatePosition ? value : jogPosition + value;
    const bool allowed = absoluteGatePosition ? (value == FOOD_CLOSED_ANGLE || value == GATE_CENTER_ANGLE || value == FOOD_OPEN_ANGLE)
                                              : (abs(value) <= 5 && value != 0);
    if (local || !armed || jogPosition < 0 || !p["value"].is<int>() ||
        !allowed || !between(position, 0, 180)) {
      reply(id, "rejected", "gate_jog_interlock");
      return;
    }
    if (!angle(FOOD, int(position))) {
      leaveGateSetup();
      reply(id, "failed", "servo_output");
      return;
    }
    jogPosition = int(position);
    motionEpoch++;
    commandId = id;
    deadline = millis() + 500;
    mode = CALIBRATING;
    reply(id, "running");
    return;
  }
  const bool timedServing = type == "serve_timed_food";
  if (timedServing || type == "serve_food") {
    if (tagNearPlate()) {
      reply(id, "rejected", "pet_near_plate");
      return;
    }
    const auto &servo = cfg.food;
    if (local || !(timedServing ? servingEnabled() : readyToServe())) {
      reply(id, "rejected", "actuator_not_ready");
      return;
    }
    const float g = stableWeight() ? grams() : NAN;
    if (!timedServing && !isfinite(g)) {
      reply(id, "rejected", "sensor_interlock");
      return;
    }
    if (!timedServing && (!between(value, 1, servo.maximum) || g + value + servo.tolerance > 5000 ||
                          value <= servo.tolerance)) {
      reply(id, "rejected", "amount_out_of_range");
      return;
    }
    const int opened = timedServing && !validFood(servo) ? FOOD_OPEN_ANGLE : servo.opened;
    if (!angle(FOOD, opened)) {
      servingStopped = true;
      reply(id, "failed", "servo_output");
      return;
    }
    commandId = id;
    motionEpoch++;
    timedFood = timedServing;
    initial = g;
    target = timedServing ? 0 : value;
    progress = 0;
    fine = false;
    lastProgress = millis();
    deadline = lastProgress + (timedServing ? FOOD_OPEN_MS : servo.limit - servo.travel);
    mode = SERVING_FOOD;
    reply(id, "running");
    return;
  }

  Settings next = cfg;
  float raw = weight.value(), mm = distance.value();
  if (type == "tare" && stableWeight()) {
    next.tare = lround(raw);
    next.tared = true;
  } else if (type == "weight" && next.tared && stableWeight() && between(value, 1, 5000) &&
             abs(raw - next.tare) > 8)
    next.scale = (raw - next.tare) / value;
  else if (type == "empty" && distance.stable(10)) {
    next.empty = mm;
    next.full = 0;
  } else if (type == "full" && distance.stable(10) && next.empty - mm > 10)
    next.full = mm;
  else if (type == "thresholds" && between(value, 0, 100) && between(num("low"), 1, 99)) {
    next.zero = value;
    next.low = num("low");
  } else if (type == "stability" && p["value"].is<uint32_t>() && between(value, 1, 100000)) {
    next.stableCounts = value;
  } else if (type == "food_servo") {
    if (!p["closed"].is<int>() || !p["opened"].is<int>() || !p["travel"].is<uint32_t>() ||
        !p["limit"].is<uint32_t>() || !between(num("maximum"), 1, 5000)) {
      reply(id, "rejected", "invalid_servo");
      return;
    }
    ServoConfig s{p["closed"].as<int>(),
                  p["opened"].as<int>(),
                  p["fine"] | -1,
                  p["travel"].as<uint32_t>(),
                  p["limit"].as<uint32_t>(),
                  p["no_flow"] | 0u,
                  num("maximum"),
                  num("tolerance"),
                  num("fine_at")};
    if (!validFood(s) || armed) {
      reply(id, "rejected", "invalid_servo");
      return;
    }
    next.food = s;
    jogPosition = -1;
  } else {
    reply(id, "rejected", "invalid_or_unstable");
    if (local)
      Serial.println("Orden rechazada.");
    return;
  }
  bool ok = save(next);
  if (ok)
    motionEpoch++;
  reply(id, ok ? "done" : "failed", ok ? nullptr : "settings_not_saved");
  if (local)
    Serial.println(ok ? "Guardado" : "No guardado");
}
void snapshot() {
  static uint32_t sequence = 0;
  float g = grams(), d = distance.value();
  bool weightCal = cfg.tared && cfg.scale != 0, foodCal = cfg.full > 0 && cfg.empty > cfg.full;
  JsonDocument doc;
  doc["version"] = 4;
  doc["sequence"] = ++sequence;
  doc["motion_epoch"] = motionEpoch;
  doc["device"] = "device01";
  doc["session"] = session.load();
  doc["peso_raw"] = nullptr;
  doc["distancia_mm"] = nullptr;
  doc["nivel_pct"] = nullptr;
  doc["gramos"] = nullptr;
  if (weight.fresh())
    doc["peso_raw"] = lround(weight.value() - cfg.tare);
  if (isfinite(d))
    doc["distancia_mm"] = lround(d);
  if (foodCal && isfinite(d))
    doc["nivel_pct"] =
        lround(constrain((cfg.empty - d) * 100 / (cfg.empty - cfg.full), 0.f, 100.f));
  if (isfinite(g))
    doc["gramos"] = g;
  doc["estados"]["gramos"] = !weight.fresh() ? "unavailable"
                             : !weightCal    ? "pending"
                             : isfinite(g)   ? "ok"
                                             : "unavailable";
  doc["estados"]["nivel_pct"] = !isfinite(d) ? "unavailable" : foodCal ? "ok" : "pending";
  doc["rfid_ready"] = readerReady;
  doc["rfid_busy"] = enrollmentId != 0;
  doc["rfid_crowded"] = crowded && millis() - crowdedAt <= 2800;
  auto tags = doc["tags"].to<JsonArray>();
  if (readerReady && !enrollmentId) {
    for (const auto &o : observations)
      if (o.uid[0] && millis() - o.seen <= 2800)
        tags.add(o.uid);
  }
  doc["servo_calibrated"] = validFood(cfg.food);
  doc["food_ready"] = readyToServe();
  doc["timed_food_ready"] = servingEnabled();
  doc["gate_position_supported"] = true;
  doc["gate_angle"] = nullptr;
  if (jogPosition >= 0)
    doc["gate_angle"] = jogPosition;
  doc["estable"] = stableWeight();
  doc["bajo_pct"] = cfg.low;
  doc["modo"] = mode == CLOSING        ? "closing_food"
                : mode == SERVING_FOOD ? "food"
                : mode == CALIBRATING  ? "calibrating"
                : mode == ERROR        ? "error"
                                       : "idle";
  doc["habilitado"] = armed;
  doc["progreso"] = nullptr;
  if (mode == SERVING_FOOD && !timedFood)
    doc["progreso"] = constrain(progress * 100 / target, 0.f, 100.f);
  outputPacket(doc, telemetry, true);
}
void setup() {
  Serial.begin(115200);
  pinMode(GATE_SETUP_BUTTON, INPUT_PULLUP);
  digitalWrite(FOOD, LOW);
  pinMode(FOOD, OUTPUT);
  nvs.begin("chitito-v4");
  Settings stored;
  if (nvs.getBytesLength("settings") == sizeof stored &&
      nvs.getBytes("settings", &stored, sizeof stored) == sizeof stored && validSettings(stored)) {
    cfg = stored;
  } else {
    Preferences legacy;
    LegacySettings old;
    if (legacy.begin("chitito-v3", true) && legacy.getBytesLength("settings") == sizeof old &&
        legacy.getBytes("settings", &old, sizeof old) == sizeof old && old.version == 3) {
      Settings migrated;
      migrated.tare = old.tare;
      migrated.tared = old.tared;
      migrated.scale = old.scale;
      migrated.stableCounts = old.stableCounts;
      migrated.zero = old.zero;
      migrated.empty = old.empty;
      migrated.full = old.full;
      migrated.low = old.low;
      if (validSettings(migrated)) {
        cfg = migrated;
        save(migrated);
      }
    }
  }
  SPI.begin(RFID_SCK, RFID_MISO, RFID_MOSI, RFID_SS);
  rfid.PCD_Init();
  scale.begin(17, 16);
  Wire.begin(21, 22);
  Wire.setClock(400000);
  Wire.setTimeOut(20);
  tof.setTimeout(40);
  commands = xQueueCreate(4, sizeof(Packet));
  reports = xQueueCreate(8, sizeof(Packet));
  telemetry = xQueueCreate(1, sizeof(Packet));
  if (!commands || !reports || !telemetry) {
    Serial.println("Sin memoria para comunicación");
    return;
  }
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  configTime(0, 0, "pool.ntp.org", "time.google.com");
  tls.setCACert(MQTT_CA_CERT);
  tls.setHandshakeTimeout(3);
  mqtt.setServer(MQTT_HOST, MQTT_PORT);
  mqtt.setSocketTimeout(3);
  mqtt.setBufferSize(1200);
  mqtt.setCallback(receive);
  xTaskCreate(network, "chitito-mqtt", 8192, nullptr, 1, nullptr);
}
void loop() {
  static uint32_t hx = 0, tofAt = 0, retry = 0, oldSnapshot = 0;
  static bool tofReady = false;
  static String line;
  static bool overflow = false;
  uint32_t now = millis();
  pollGateSetupButton(now);
  if (now - hx >= 80 && scale.is_ready()) {
    hx = now;
    long v = scale.read();
    if (v <= -8388608 || v >= 8388607)
      weight.clear();
    else
      weight.add(v);
  }
  tickActuators();
  if (mode == IDLE || mode == ERROR) {
    if (!tofReady && now - retry >= 3000) {
      retry = now;
      tofReady = tof.init() && tof.setDistanceMode(VL53L1X::Short) &&
                 tof.setMeasurementTimingBudget(50000);
      if (tofReady) {
        tof.startContinuous(100);
        tofAt = millis();
      }
    }
    if (tofReady && tof.dataReady()) {
      tofAt = millis();
      uint16_t d = tof.read(false);
      if (d && tof.ranging_data.range_status == VL53L1X::RangeValid)
        distance.add(d);
      else
        distance.clear();
    }
    if (tofReady && millis() - tofAt > 600) {
      distance.clear();
      tofReady = false;
    }
  }
  if (mode == IDLE)
    scanTags();
  Packet packet;
  JsonDocument doc;
  if (commands && xQueueReceive(commands, &packet, 0) == pdTRUE &&
      !deserializeJson(doc, packet.text))
    dispatch(doc.as<JsonObjectConst>(), false);
  for (int i = 0; i < 64 && Serial.available(); i++) {
    char c = Serial.read();
    if (c == '\n') {
      line.trim();
      if (!overflow && line == "leer")
        Serial.printf("HX %.0f, amplitud %.0f, estable %d, ToF %.0f mm, RFID %d, modo %d\n",
                      weight.value(), weight.spread(), stableWeight(), distance.value(),
                      readerReady, mode);
      else if (!overflow && !deserializeJson(doc, line))
        dispatch(doc.as<JsonObjectConst>(), true);
      line = "";
      overflow = false;
    } else if (line.length() < 400)
      line += c;
    else
      overflow = true;
  }
  if (telemetry && now - oldSnapshot >= 500) {
    oldSnapshot = now;
    snapshot();
  }
  delay(1);
}
