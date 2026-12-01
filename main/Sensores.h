#pragma once
#include <Arduino.h>
#include <Preferences.h>
#include <algorithm>
#include <math.h>

// GPIO del Taller 9, salvo los tres puntos de agua del montaje actualizado.
constexpr int aguaPins[] = {16, 17, 36};
struct Ajustes {
  long tara;
  bool tarado;
  float factor, vacio, lleno, minimoPlato, bajoComida;
  int activo[3], tramo[3];
  float tdsK, clara, intermedia, turbia;
};
Preferences memoria;
Ajustes cal = {};
struct Ventana {
  float muestras[5] = {};
  int cantidad = 0, indice = 0;
  unsigned long ultima = 0;
  void agregar(float v) {
    muestras[indice] = v;
    indice = (indice + 1) % 5;
    if (cantidad < 5)
      cantidad++;
    ultima = millis();
  }
  void limpiar() { cantidad = indice = 0; }
  float valor() const {
    if (cantidad < 5 || millis() - ultima > 1800)
      return NAN;
    float copia[5];
    std::copy(muestras, muestras + 5, copia);
    std::sort(copia, copia + 5);
    return copia[2];
  }
};
Ventana peso, distancia, tds, optica;
float ppmBase(float mv) {
  float v = mv / 1000;
  return 0.5f * ((133.42f * v - 255.86f) * v + 857.39f) * v;
}
unsigned long ultimaAgua = 0;
int patron = -1, repeticiones = 0;
bool aguaConfigurada() {
  return cal.tramo[0] > 0 && cal.tramo[1] > cal.tramo[0] && cal.tramo[2] > cal.tramo[1] &&
         cal.tramo[2] <= 100;
}
int tramoAgua() {
  if (!aguaConfigurada() || repeticiones < 5 || millis() - ultimaAgua > 1800)
    return -1;
  switch (patron) {
  case 0:
    return 0;
  case 1:
    return 1;
  case 3:
    return 2;
  case 7:
    return 3;
  default:
    return -1;
  }
}
void muestrearAgua() {
  if (millis() - ultimaAgua > 1800)
    repeticiones = 0;
  ultimaAgua = millis();
  int actual = 0;
  for (int i = 0; i < 3; i++)
    if (digitalRead(aguaPins[i]) == cal.activo[i])
      actual |= 1 << i;
  repeticiones = actual == patron ? min(repeticiones + 1, 5) : 1;
  patron = actual;
  int mv = analogReadMilliVolts(34);
  if (mv > 0 && mv <= 2300)
    tds.agregar(mv);
  else
    tds.limpiar();
  mv = analogReadMilliVolts(35);
  if (mv > 0 && mv < 3100)
    optica.agregar(mv);
  else
    optica.limpiar();
}
