#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <PubSubClient.h>
#include <ArduinoJson.h>
#include <HX711.h>
#include <VL53L1X.h>
#include <Wire.h>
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
std::atomic<uint32_t> session{0};
struct Packet {
  char text[1024];
};
QueueHandle_t commands, reports, telemetry;

enum Mode { IDLE, SERVING_FOOD, SERVING_WATER, PUMP_RUNNING, CLOSING, ERROR };
Mode mode = IDLE;
bool armed = false, fine = false, waterCycle = false;
uint32_t started = 0, deadline = 0, closedAt = 0, lastPump = 0, lastProgress = 0;
Orders orders;
uint64_t commandId = 0;
float initial = 0, target = 0, progress = 0, waterEstimate = 0;
const char *failure = nullptr;
uint32_t sampleWaterMs = 0;
bool waterTest = false;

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
void reply(uint64_t id, const char *state, const char *error = nullptr, float amount = NAN) {
  if (!id)
    return;
  JsonDocument doc;
  doc["id"] = id;
  doc["state"] = state;
  if (error)
    doc["error"] = error;
  if (isfinite(amount))
    doc["amount"] = amount;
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
void closeGate(const char *why) {
  failure = why;
  const auto &s = waterCycle ? cfg.water : cfg.food;
  if (!angle(waterCycle ? WATER : FOOD, s.closed))
    failure = "servo_output";
  closedAt = millis();
  mode = CLOSING;
}
bool reached(uint32_t at) { return int32_t(millis() - at) >= 0; }
void tickActuators() {
  uint32_t now = millis();
  if (mode == PUMP_RUNNING && (!armed || !wet() || reached(deadline))) {
    digitalWrite(PUMP, LOW);
    mode = IDLE;
    lastPump = now;
  }
  if (mode == SERVING_WATER) {
    if (!armed || !wet())
      closeGate("water_interlock");
    else if (reached(deadline))
      closeGate(nullptr);
  }
  if (mode == SERVING_FOOD) {
    float g = grams();
    if (waterTest) {
      if (!armed || reached(deadline))
        closeGate(armed ? nullptr : "stopped");
    } else if (!armed || !isfinite(g) || g < initial - cfg.food.tolerance || reached(deadline)) {
      closeGate("food_interlock");
    } else {
      float added = g - initial;
      if (added >= target - cfg.food.tolerance)
        closeGate(nullptr);
      else if (added > progress + max(1.0f, cfg.zero)) {
        progress = added;
        lastProgress = now;
      } else if (now - lastProgress >= cfg.food.noFlow)
        closeGate("no_food_flow");
      if (mode == SERVING_FOOD && !fine && cfg.food.fineAt > 0 &&
          target - added <= cfg.food.fineAt) {
        fine = true;
        if (!angle(FOOD, cfg.food.fine))
          closeGate("servo_output");
      }
    }
  }
  if (mode == CLOSING) {
    auto &s = waterCycle ? cfg.water : cfg.food;
    if (now - closedAt >= s.travel) {
      float end = grams();
      float actual = waterCycle ? (!failure ? waterEstimate : NAN) : max(0.f, end - initial);
      if (!waterCycle && !waterTest && (!isfinite(end) || !stableWeight())) {
        if (now - closedAt < s.travel + 1200)
          return;
        failure = "unstable_final_weight";
        actual = NAN;
      }
      if (!waterCycle && !waterTest && !failure && abs(actual - target) > s.tolerance)
        failure = "outside_tolerance";
      if (waterCycle && waterTest && !failure)
        sampleWaterMs = deadline - started;
      int pin = waterCycle ? WATER : FOOD;
      ledcDetach(pin);
      pinMode(pin, OUTPUT);
      digitalWrite(pin, LOW);
      reply(commandId, failure ? "failed" : "done", failure, actual);
      commandId = 0;
      mode = failure ? ERROR : IDLE;
      if (failure)
        armed = false;
    }
  }
  if (mode == IDLE && armed && cfg.pumpEnabled && validPump(cfg) && wet() &&
      now - lastPump >= cfg.pumpWait) {
    deadline = now + min(cfg.pumpOn, cfg.pumpMax);
    mode = PUMP_RUNNING;
    digitalWrite(PUMP, HIGH);
  }
}
// Separate NVS key keeps existing food and water settings compatible.
float waterReference = 0;
int levelCheck = -1;
uint32_t levelCheckAt = 0, outsideSince = 0;
bool outsideTracking = false;

const char *waterTrend(float mv) {
  if (!between(waterReference, 1, 2300)) return "pending";
  if (!wet() || !isfinite(mv)) {
    outsideTracking = false;
    return "unavailable";
  }
  // Minimum signal difference and persistence suppress brief fluctuations.
  const float deviation = abs(mv - waterReference);
  if (deviation <= max(20.f, waterReference * 0.15f)) {
    outsideTracking = false;
    return "similar";
  }
  if (!outsideTracking) {
    outsideTracking = true;
    outsideSince = millis();
  }
  return millis() - outsideSince >= 10000 ? "changed" : "checking";
}

void dispatch(JsonObjectConst order, bool local) {
  uint64_t id = 0;
  if (!local) {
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
    armed = false;
    tickActuators();
    return;
  }
  if (local && (type == "arm" || type == "reset") && (mode == IDLE || mode == ERROR)) {
    armed = type == "arm";
    mode = IDLE;
    lastPump = millis();
    return;
  }
  if (mode != IDLE) {
    reply(id, "rejected", "busy");
    return;
  }
  JsonObjectConst p = order["params"].as<JsonObjectConst>();
  auto num = [p](const char *key) { return p[key].is<float>() ? p[key].as<float>() : NAN; };
  float value = num("value");
  if (local && type == "test_pump" && armed && wet() && validPump(cfg) &&
      between(value, 1, cfg.pumpMax)) {
    deadline = millis() + uint32_t(value);
    mode = PUMP_RUNNING;
    digitalWrite(PUMP, HIGH);
    return;
  }
  Settings next = cfg;
  if (type == "serve_food" || type == "serve_water" || type == "test_food" ||
      type == "test_water") {
    bool test = type.startsWith("test_");
    bool water = type == "serve_water" || type == "test_water";
    const auto &s = water ? cfg.water : cfg.food;
    if (!armed || (test && !local) || !(water ? validServo(s, 5000) : validFood(s))) {
      reply(id, "rejected", "actuator_not_ready");
      return;
    }
    float g = grams();
    if (water ? !wet() : (!test && (!isfinite(g) || !stableWeight()))) {
      reply(id, "rejected", "sensor_interlock");
      return;
    }
    uint32_t duration = s.limit - s.travel;
    if (test) {
      if (!between(value, s.travel, duration)) {
        Serial.println("Tiempo de prueba inválido.");
        return;
      }
      duration = value;
    } else if (!between(value, 1, s.maximum) ||
               (!water && (g + value + s.tolerance > 5000 || value <= s.tolerance))) {
      reply(id, "rejected", "amount_out_of_range");
      return;
    } else if (water) {
      float ms = value * 1000 / cfg.mlPerSecond;
      if (!between(ms, s.travel, duration)) {
        reply(id, "rejected", "water_calibration_or_limit");
        return;
      }
      duration = ms;
    }
    if (!angle(water ? WATER : FOOD, s.opened)) {
      reply(id, "failed", "servo_output");
      return;
    }
    commandId = id;
    waterCycle = water;
    waterTest = test;
    if (water && test)
      sampleWaterMs = 0;
    waterEstimate = water ? duration * cfg.mlPerSecond / 1000 : NAN;
    initial = g;
    target = value;
    progress = 0;
    fine = false;
    lastProgress = started = millis();
    deadline = started + duration;
    mode = water ? SERVING_WATER : SERVING_FOOD;
    reply(id, "running");
    return;
  }

  float raw = weight.value(), mm = distance.value(), mv = tds.value();
  if (type == "water_dry" || type == "water_wet" || type == "water_reference") {
    if (armed) { reply(id, "rejected", "actuator_interlock"); return; }
    if (type == "water_reference") {
      if (!wet() || !tds.stable(20) || !between(mv, 1, 2300)) {
        reply(id, "rejected", "water_reference_unstable");
        return;
      }
      if (nvs.putFloat("water-ref", mv) != sizeof(float)) {
        reply(id, "failed", "settings_not_saved");
        return;
      }
      waterReference = mv;
      outsideTracking = false;
    } else {
      const int expected = type == "water_wet" ? LEVEL_WET : LEVEL_DRY;
      const bool stable = millis() - lastWetSample <= 150 &&
        (expected == LEVEL_WET ? wetSamples >= 5 : drySamples >= 5);
      if (!stable || digitalRead(LEVEL) != expected) {
        reply(id, "rejected", "water_level_not_detected");
        return;
      }
      if (levelCheck >= 0 && levelCheck != expected && millis() - levelCheckAt <= 1200000) {
        next.levelVerified = true;
        if (!save(next) || nvs.putBool("water-high-ok", true) != sizeof(bool)) {
          reply(id, "failed", "settings_not_saved");
          return;
        }
        highLevelVerified = true;
        levelCheck = -1;
      } else {
        levelCheck = expected;
        levelCheckAt = millis();
      }
    }
    reply(id, "done");
    return;
  }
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
  } else if (type == "tds" && between(value, 1, 1000) && tds.stable(20) && mv > 0)
    next.tdsScale = value / ppmBase(mv);
  else if (type == "tds_limits" && between(value, 0, 999) &&
           between(num("high"), value + 1, 1000)) {
    next.tdsLow = value;
    next.tdsHigh = num("high");
  } else if (type == "water_volume" && sampleWaterMs && between(value, 1, 5000)) {
    next.mlPerSecond = value * 1000 / sampleWaterMs;
  } else if (type == "food_servo" || type == "water_servo") {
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
    if (type == "food_servo" ? !validFood(s) : !validServo(s, 5000)) {
      reply(id, "rejected", "invalid_servo");
      return;
    }
    if (type == "food_servo")
      next.food = s;
    else {
      next.water = s;
      next.mlPerSecond = 0;
      sampleWaterMs = 0;
    }
    armed = false;
  } else if (type == "pump" && p["enabled"].is<bool>() && p["on"].is<uint32_t>() &&
             p["wait"].is<uint32_t>() && p["max"].is<uint32_t>()) {
    next.pumpEnabled = p["enabled"];
    next.pumpOn = p["on"];
    next.pumpWait = p["wait"];
    next.pumpMax = p["max"];
    if (!validPump(next)) {
      reply(id, "rejected", "invalid_pump");
      return;
    }
    armed = false;
  } else {
    reply(id, "rejected", "invalid_or_unstable");
    if (local)
      Serial.println("Orden rechazada.");
    return;
  }
  bool ok = save(next);
  reply(id, ok ? "done" : "failed", ok ? nullptr : "settings_not_saved");
  if (local)
    Serial.println(ok ? "Guardado" : "No guardado");
}
void snapshot() {
  float g = grams(), d = distance.value(), v = tds.value();
  bool weightCal = cfg.tared && cfg.scale != 0, foodCal = cfg.full > 0 && cfg.empty > cfg.full;
  float ppm = cfg.tdsScale > 0 && isfinite(v) ? cfg.tdsScale * ppmBase(v) : NAN;
  JsonDocument doc;
  doc["version"] = 3;
  doc["device"] = "device01";
  doc["session"] = session.load();
  doc["peso_raw"] = nullptr;
  doc["distancia_mm"] = nullptr;
  doc["nivel_pct"] = nullptr;
  doc["gramos"] = nullptr;
  doc["ppm"] = nullptr;
  if (weight.fresh())
    doc["peso_raw"] = lround(weight.value() - cfg.tare);
  if (isfinite(d))
    doc["distancia_mm"] = lround(d);
  if (foodCal && isfinite(d))
    doc["nivel_pct"] =
        lround(constrain((cfg.empty - d) * 100 / (cfg.empty - cfg.full), 0.f, 100.f));
  if (isfinite(g))
    doc["gramos"] = g;
  if (between(ppm, 0, 1000))
    doc["ppm"] = ppm;
  doc["estados"]["gramos"] = !weight.fresh() ? "unavailable"
                             : !weightCal    ? "pending"
                             : isfinite(g)   ? "ok"
                                             : "unavailable";
  doc["estados"]["nivel_pct"] = !isfinite(d) ? "unavailable" : foodCal ? "ok" : "pending";
  doc["estados"]["ppm"] = !tds.fresh()            ? "unavailable"
                          : cfg.tdsScale == 0     ? "pending"
                          : between(ppm, 0, 1000) ? "ok"
                                                  : "unavailable";
  if (levelCheck >= 0 && millis() - levelCheckAt > 1200000) levelCheck = -1;
  doc["agua_prueba"] = levelCheck == LEVEL_WET ? "wet" : levelCheck == LEVEL_DRY ? "dry" : "none";
  doc["tds_cambio"] = waterTrend(v);
  doc["agua"] = !waterKnown() ? "unknown" : wet() ? "enough" : "low";
  doc["tds_estado"] = !tds.fresh()                            ? "unavailable"
                      : cfg.tdsScale == 0 || cfg.tdsHigh == 0 ? "pending"
                      : !between(ppm, 0, 1000)                ? "unavailable"
                      : between(ppm, cfg.tdsLow, cfg.tdsHigh) ? "normal"
                                                              : "maintenance";
  doc["estable"] = stableWeight();
  doc["bajo_pct"] = cfg.low;
  doc["modo"] = mode == CLOSING         ? (waterCycle ? "closing_water" : "closing_food")
                : mode == SERVING_FOOD  ? "food"
                : mode == SERVING_WATER ? "water"
                : mode == PUMP_RUNNING  ? "pump"
                : mode == ERROR         ? "error"
                                        : "idle";
  doc["habilitado"] = armed;
  doc["progreso"] = nullptr;
  if (mode == SERVING_FOOD && !waterTest)
    doc["progreso"] = constrain(progress * 100 / target, 0.f, 100.f);
  if (mode == SERVING_WATER && !waterTest)
    doc["progreso"] = constrain((millis() - started) * 100.f / (deadline - started), 0.f, 100.f);
  outputPacket(doc, telemetry, true);
}
void setup() {
  Serial.begin(115200);
  for (int pin : {PUMP, FOOD, WATER}) {
    digitalWrite(pin, LOW);
    pinMode(pin, OUTPUT);
  }
  pinMode(LEVEL, INPUT_PULLDOWN);
  analogSetPinAttenuation(34, ADC_11db);
  nvs.begin("chitito-v3");
  highLevelVerified = nvs.getBool("water-high-ok", false);
  waterReference = nvs.getFloat("water-ref", 0);
  Settings stored;
  if (nvs.getBytesLength("settings") == sizeof stored &&
      nvs.getBytes("settings", &stored, sizeof stored) == sizeof stored && validSettings(stored))
    cfg = stored;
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
  static uint32_t hx = 0, tofAt = 0, retry = 0, levelAt = 0, oldSnapshot = 0, analogAt = 0;
  static bool tofReady = false;
  static String line;
  static bool overflow = false;
  uint32_t now = millis();
  if (now - levelAt >= 20) {
    if (now - levelAt > 150)
      wetSamples = drySamples = 0;
    levelAt = lastWetSample = now;
    bool active = digitalRead(LEVEL) == LEVEL_WET;
    wetSamples = active ? min(5, wetSamples + 1) : 0;
    drySamples = active ? 0 : min(5, drySamples + 1);
  }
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
  if (now - analogAt >= 100) {
    analogAt = now;
    int mv = analogReadMilliVolts(34);
    if (mv > 0 && mv <= 2300)
      tds.add(mv);
    else
      tds.clear();
  }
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
        Serial.printf("HX %.0f, amplitud %.0f, estable %d, ToF %.0f mm, nivel GPIO %d, TDS %.0f "
                      "mV, modo %d\n",
                      weight.value(), weight.spread(), stableWeight(), distance.value(),
                      digitalRead(LEVEL), tds.value(), mode);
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
