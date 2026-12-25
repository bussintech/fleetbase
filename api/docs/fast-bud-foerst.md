# Fast bud først (route priority)

Et bud, der allerede kører samme rute på samme tidspunkt, får en ny lignende ordre tilbudt alene i et kort tidsrum (30 sek. som standard). Siger buddet nej eller svarer ikke, går ordren videre til de andre efter den valgte reservestrategi (som standard: alle bud i nærheden på én gang).

"Samme rute" betyder, at afhentningerne ligger tæt på hinanden (fx to restauranter side om side) og afleveringerne også gør. "Samme tidspunkt" betyder samme tid på dagen, i dag eller tidligere dage. Et bud, der allerede har det maksimale antal igangværende ordrer, får ikke forspring.

## Slå det til

I Fleet-Ops' indstillinger for udsendelse vælges strategien **Fast bud først (samme rute og tidspunkt)**.

## Indstillinger

Indstillingerne gælder for firmaet, og hvert serviceområde kan have sine egne afvigelser.

| Indstilling | Standard | Betydning |
|---|---|---|
| `enabled` | true | Slår forspringet til/fra |
| `window` | 30 | Sekunder buddet har ordren alene (5–300) |
| `pickup_radius` | 500 | Meter mellem afhentningssteder (50–10000) |
| `dropoff_radius` | 1000 | Meter mellem afleveringssteder (50–20000) |
| `time_window` | 30 | Minutter mellem tidspunkterne på dagen (5–240) |
| `lookback_days` | 14 | Hvor mange dage tilbage tidligere ordrer tæller (1–90) |
| `max_orders` | 2 | Højst så mange ufærdige ordrer pr. bud, inkl. den nye (1–10) |
| `fallback` | broadcast | Strategien efter forspringet (`broadcast` eller `sequential`) |

API til administrationen (kræver login):

- `GET  /int/v1/atethat/route-priority-settings` – firmaets og alle områders indstillinger
- `POST /int/v1/atethat/route-priority-settings` – gem firmaets indstillinger
- `POST /int/v1/atethat/route-priority-settings/areas/{serviceområde-id}` – gem et områdes afvigelser (tom krop fjerner dem)

Et bud kan fravælge ordningen med `route_priority: false` i sine meta-data.
