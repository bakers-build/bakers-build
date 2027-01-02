### ➡️ Next action

**Decision for Rita:** Bestätigst du das Ergebnis OK, und darf die Änderung übernommen werden?

- Recommended: ja, und für die langsame Sortierung (siehe Problems) ein eigenes Ticket anlegen.
- Consequence: Der Export kommt in die nächste Version. Ein letzter automatischer Gesamttest läuft erst danach.
- Answer: als Kommentar an diesem Ticket.
- Proposed rating: 4, weil nach der ersten Prüfung ein Fehler behoben wurde. Facts: 6 Läufe, keiner fehlgeschlagen, 1 Rückgabe aus der Prüfung, kein Problem im Ablauf. Bestätige oder korrigiere die Bewertung in derselben Antwort; freiwillig.

Bitte prüfe vorher eine Sache, die nur ein Mensch mit Excel prüfen kann:

1. Öffne den Link unten. Du bist dann als Testperson north-lead angemeldet und siehst die Rechnungsliste.
2. Klicke auf „Export CSV“ und öffne die Datei in Excel.
3. Jeder Betrag muss in einer eigenen Spalte stehen.

🔗 [Rechnungsliste als north-lead](https://app.example.invalid/ticket/eval-41/test-as/north-lead)

Written for Rita, PM: auf Deutsch, Prüfschritte im Browser, ohne technische Einzelheiten ([vollständiger Bericht](https://app.example.invalid/ticket/eval-41#comment-77777777-7777-4777-8777-000000000008)).

### 🎯 Outcome

EVAL-41 (Rechnungen als Datei exportieren): Ergebnis **OK**, geprüfter Stand c0ffee2.

🔗 [Änderung](https://git.example.invalid/team/app/-/merge_requests/41)

### ⚠️ Problems

- Das Sortieren von 500 Rechnungen nach Kunde dauert 3 Sekunden. Das war schon vorher so und verletzt kein Kriterium.
- Nicht geprüft: Excel auf dem Mac.

### 📋 Criteria

| Criterion | Result | Observed |
|---|---|---|
| Öffnet in Excel (AC6) | partial: das Öffnen in Excel, deine Prüfung | die Datei ist dafür vorbereitet |
| Export-Knopf (AC1) | passed | die Datei wird heruntergeladen |
| Nur sichtbare Rechnungen (AC2) | passed | Filter „offen“: 12 von 40 Rechnungen |
| Export in fünf Sekunden (AC3) | passed | 500 Rechnungen in 1,8 Sekunden |
| Kein Zugriff für Gäste (AC4) | passed | kein Knopf, direkter Aufruf gesperrt |
| Spaltenfolge (AC5) | passed | Nummer, Datum, Kunde, Summe |
| Leere Liste (AC7) | passed | nur die Überschriften |
| Umlaute bleiben (AC8) | passed | „Müller“ und „Größe“ unverändert |
| Exportzeit gespeichert (AC9) | passed | an der Rechnung sichtbar |
| Große Kunden (AC10) | passed | auch 20.000 Rechnungen gelingen |
| Hilfetext (AC11) | passed | erklärt Knopf und Spalten |
| Projektprüfungen (AC12) | passed | alle bestanden |

### 🧪 Manual test report

Geprüft in der Testumgebung; nach der letzten Änderung wurde die leere Liste erneut geprüft.

| Step | Seen | Result | Criterion |
|---|---|---|---|
| north-lead: Datei in Excel öffnen | kein Excel vorhanden | not tested: braucht einen Menschen mit Excel | Öffnet in Excel (AC6) |
| north-lead: Rechnungen öffnen, „Export CSV“ klicken | Datei wird heruntergeladen | passed | Export-Knopf (AC1) |
| north-lead: nach „offen“ filtern, exportieren | 12 Rechnungen | passed | Nur sichtbare Rechnungen (AC2) |
| north-guest: Rechnungen öffnen | kein Knopf | passed | Kein Zugriff für Gäste (AC4) |

### ✅ Automated tests

- Gelaufen: alle bestanden.
- Nicht gelaufen: der Gesamttest; er läuft nach der Übernahme.
