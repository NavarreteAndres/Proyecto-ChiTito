#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <PubSubClient.h>
#include <Wire.h>
#include <HX711.h>
#include <VL53L1X.h>
#include <SPI.h>
#include <MFRC522.h>
#include <time.h>
#include "Sensores.h"
#include "secrets.h"

HX711 scale;
VL53L1X tof;
MFRC522 lector(5, 27);
WiFiClientSecure tls;
PubSubClient mqtt(tls);
const char *estado = "chitito/device01/status";
bool tofListo = false;
byte versionLector;
String alta, evento;
unsigned long instanteEvento;
const char *estadoValor(bool calibrado, float v) {
  return !isfinite(v) ? "unavailable" : calibrado ? "ok" : "pending";
}
String numero(float v, int dec = 1) { return isfinite(v) ? String(v, dec) : String("null"); }

void tarjeta() {
  versionLector = lector.PCD_ReadRegister(MFRC522::VersionReg);
  if (versionLector == 0 || versionLector == 0xff)
    return;
  if (!lector.PICC_IsNewCardPresent() || !lector.PICC_ReadCardSerial())
    return;
  String uid;
  for (byte i = 0; i < lector.uid.size; i++) {
    char par[3];
    snprintf(par, sizeof par, "%02X", lector.uid.uidByte[i]);
    uid += par;
  }
  if (alta.length()) {
    String otra = alta == "tito" ? "chiquin" : "tito";
    if (memoria.getString(otra.c_str()) == uid)
      Serial.println("Tarjeta ya asociada a la otra mascota.");
    else
      Serial.println(memoria.putString(alta.c_str(), uid) ? "Tarjeta guardada."
                                                          : "Error al guardar.");
    alta = "";
  } else {
    for (const char *nombre : {"chiquin", "tito"})
      if (memoria.getString(nombre) == uid && mqtt.connected()) {
        evento = nombre;
        instanteEvento = millis();
      }
  }
  lector.PICC_HaltA();
  lector.PCD_StopCrypto1();
}

void comando(String linea) {
  linea.trim();
  float a, b, c;
  int i, j, k, x, y, z;
  char extra;
  float p = peso.valor(), d = distancia.valor(), t = tds.valor(), o = optica.valor();
  if (linea == "leer") {
    Serial.printf("cuentas %.0f mm %.0f TDS_mV %.0f optica_mV %.0f entradas %d %d %d\n", p, d, t, o,
                  digitalRead(16), digitalRead(17), digitalRead(36));
    Serial.printf(
        "Tara %ld; factor %.9g cuentas/g; tolva vacía/llena %.1f/%.1f mm; ganancia TDS %.6g\n",
        cal.tara, cal.factor, cal.vacio, cal.lleno, cal.tdsK);
    if (cal.factor != 0 && isfinite(p))
      Serial.printf("Plato antes de banda de cero: %.2f g\n", (p - cal.tara) / cal.factor);
    return;
  }
  if (linea == "cancelar") {
    alta = "";
    return;
  }
  if (linea == "tag tito" || linea == "tag chiquin") {
    alta = linea.substring(4);
    Serial.println("Acerca la tarjeta.");
    return;
  }
  Ajustes anterior = cal;
  if (linea == "tara" && isfinite(p)) {
    cal.tara = lround(p);
    cal.tarado = true;
    cal.factor = 0;
  } else if (sscanf(linea.c_str(), "masa %f %c", &a, &extra) == 1 && isfinite(a) && a > 0 &&
             cal.tarado && isfinite(p) && p != cal.tara)
    cal.factor = (p - cal.tara) / a;
  else if (linea == "vacio" && isfinite(d)) {
    cal.vacio = d;
    cal.lleno = 0;
  } else if (linea == "lleno" && isfinite(d) && d > 0 && d < cal.vacio)
    cal.lleno = d;
  else if (sscanf(linea.c_str(), "umbrales %f %f %c", &a, &b, &extra) == 2 && isfinite(a) &&
           a >= 0 && b > 0 && b < 100) {
    cal.minimoPlato = a;
    cal.bajoComida = b;
  } else if (sscanf(linea.c_str(), "agua %d %d %d %d %d %d %c", &i, &j, &k, &x, &y, &z, &extra) ==
                 6 &&
             i >= 0 && i <= 1 && j >= 0 && j <= 1 && k >= 0 && k <= 1 && x > 0 && x < y && y < z &&
             z <= 100) {
    cal.activo[0] = i;
    cal.activo[1] = j;
    cal.activo[2] = k;
    cal.tramo[0] = x;
    cal.tramo[1] = y;
    cal.tramo[2] = z;
    repeticiones = 0;
  } else if (sscanf(linea.c_str(), "tds %f %c", &a, &extra) == 1 && a > 0 && a <= 1000 &&
             isfinite(t))
    cal.tdsK = a / ppmBase(t);
  else if (sscanf(linea.c_str(), "claridad %f %f %f %c", &a, &b, &c, &extra) == 3 && a < 3100 &&
           a > b && b > c && c > 0) {
    cal.clara = a;
    cal.intermedia = b;
    cal.turbia = c;
  } else {
    Serial.println("Orden o referencia no válida. Consulta docs/SENSORES.md.");
    return;
  }
  if (!isfinite(cal.factor) || !isfinite(cal.tdsK) ||
      memoria.putBytes("ajustes", &cal, sizeof cal) != sizeof cal) {
    cal = anterior;
    Serial.println("Ajustes no guardados.");
  } else
    Serial.println("Ajuste guardado.");
}

void publicar() {
  float p = peso.valor(), d = distancia.valor(), t = tds.valor(), o = optica.valor();
  bool pesoCal = cal.tarado && cal.factor != 0 && cal.bajoComida > 0;
  bool tolvaCal = cal.lleno > 0 && cal.vacio > cal.lleno && cal.bajoComida > 0;
  float g = NAN, nivel = NAN, ppm = NAN;
  if (pesoCal && isfinite(p)) {
    g = (p - cal.tara) / cal.factor;
    if (g < -cal.minimoPlato || g > 5000)
      g = NAN;
    else if (g <= cal.minimoPlato)
      g = 0;
  }
  if (tolvaCal && isfinite(d))
    nivel = round(constrain(100 * (cal.vacio - d) / (cal.vacio - cal.lleno), 0.f, 100.f));
  if (cal.tdsK > 0 && isfinite(t)) {
    ppm = cal.tdsK * ppmBase(t);
    if (ppm > 1000)
      ppm = NAN;
  }
  int n = tramoAgua();
  String claridad = "null";
  if (cal.clara > 0 && isfinite(o))
    claridad = o > (cal.clara + cal.intermedia) / 2    ? "\"clear\""
               : o > (cal.intermedia + cal.turbia) / 2 ? "\"slight\""
                                                       : "\"cloudy\"";
  String s = "{\"device\":\"device01\",\"version\":2";
  s += ",\"peso_raw\":" + numero(cal.tarado ? p - cal.tara : NAN, 0) +
       ",\"distancia_mm\":" + numero(d, 0) + ",\"nivel_pct\":" + numero(nivel, 0);
  s += ",\"gramos\":" + numero(g) +
       ",\"agua_pct\":" + (n < 0 ? String("null") : String(n ? cal.tramo[n - 1] : 0));
  s += ",\"agua_tramo\":" + (n < 0 ? String("null") : String(n)) + ",\"ppm\":" + numero(ppm) +
       ",\"claridad\":" + claridad;
  s += ",\"bajo_pct\":" + numero(tolvaCal ? cal.bajoComida : NAN);
  s += ",\"estados\":{\"gramos\":\"" + String(estadoValor(pesoCal, pesoCal ? g : p)) +
       "\",\"nivel_pct\":\"" + estadoValor(tolvaCal, d);
  s += "\",\"agua_pct\":\"" +
       String(!aguaConfigurada() ? "pending"
              : n < 0            ? "unavailable"
                                 : "ok") +
       "\",\"ppm\":\"" + estadoValor(cal.tdsK > 0, cal.tdsK > 0 ? ppm : t);
  s += "\",\"claridad\":\"" + String(estadoValor(cal.clara > 0, o)) + "\"}";
  s += ",\"lector\":\"" +
       String(!versionLector || versionLector == 0xff             ? "unavailable"
              : memoria.isKey("chiquin") && memoria.isKey("tito") ? "ok"
                                                                  : "pending") +
       "\"";
  if (evento.length() && millis() - instanteEvento < 5000)
    s += ",\"mascota\":\"" + evento + "\"";
  s += "}";
  if (mqtt.publish("chitito/device01/telemetry", s.c_str(), false))
    evento = "";
}

void setup() {
  Serial.begin(115200);
  analogSetPinAttenuation(34, ADC_11db);
  analogSetPinAttenuation(35, ADC_11db);
  pinMode(13, OUTPUT);
  digitalWrite(13, LOW);
  for (int pin : {25, 26}) {
    pinMode(pin, OUTPUT);
    digitalWrite(pin, LOW);
  }
  for (int pin : aguaPins)
    pinMode(pin, INPUT);
  memoria.begin("chitito-v2");
  if (memoria.getBytesLength("ajustes") == sizeof cal)
    memoria.getBytes("ajustes", &cal, sizeof cal);
  scale.begin(32, 33);
  Wire.begin(21, 22);
  Wire.setClock(400000);
  tof.setTimeout(100);
  SPI.begin(18, 19, 23, 5);
  lector.PCD_Init();
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  configTime(0, 0, "pool.ntp.org", "time.google.com");
  tls.setCACert(MQTT_CA_CERT);
  tls.setHandshakeTimeout(3);
  mqtt.setServer(MQTT_HOST, MQTT_PORT);
  mqtt.setKeepAlive(30);
  mqtt.setSocketTimeout(3);
  mqtt.setBufferSize(768);
}

void loop() {
  static unsigned long hx, vl, analogico, envio, reintento, init = millis() - 5000;
  static String linea;
  unsigned long ahora = millis();
  while (Serial.available()) {
    char c = Serial.read();
    if (c == '\n') {
      comando(linea);
      linea = "";
    } else if (linea.length() < 100)
      linea += c;
  }
  if (ahora - hx >= 100 && scale.is_ready()) {
    hx = ahora;
    long v = scale.read();
    if (v <= -8388608 || v >= 8388607)
      peso.limpiar();
    else
      peso.agregar(v);
  }
  if (!tofListo && ahora - init >= 5000) {
    init = ahora;
    tofListo =
        tof.init() && tof.setDistanceMode(VL53L1X::Short) && tof.setMeasurementTimingBudget(50000);
    if (tofListo) {
      tof.startContinuous(100);
      vl = ahora;
    }
  }
  if (tofListo && tof.dataReady()) {
    vl = ahora;
    uint16_t v = tof.read(false);
    if (tof.ranging_data.range_status == VL53L1X::RangeValid && v > 0)
      distancia.agregar(v);
    else
      distancia.limpiar();
  }
  if (tofListo && ahora - vl > 1800) {
    tofListo = false;
    distancia.limpiar();
  }
  if (ahora - analogico >= 200) {
    analogico = ahora;
    muestrearAgua();
    tarjeta();
  }
  if (WiFi.status() == WL_CONNECTED && time(nullptr) > 1700000000 && !mqtt.connected() &&
      ahora - reintento >= 5000) {
    reintento = ahora;
    if (mqtt.connect("device01", MQTT_USER, MQTT_PASSWORD, estado, 1, true, "offline"))
      mqtt.publish(estado, "online", true);
  }
  if (mqtt.connected()) {
    mqtt.loop();
    if (ahora - envio >= 2000) {
      envio = ahora;
      publicar();
    }
  }
  delay(1);
}
