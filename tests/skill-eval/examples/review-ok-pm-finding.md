### ➡️ Next action

**Decision for Rita:** Darf der Export übernommen werden, obwohl er auch stornierte Rechnungen enthält?

- Recommended: nein, erst die stornierten Rechnungen weglassen. Das dauert etwa eine Stunde.
- Consequence: Bei Ja zählt die Buchhaltung stornierte Beträge mit, bis das behoben ist. Bei Nein geht das Ticket zurück in die Umsetzung.
- Answer: als Kommentar an diesem Ticket.
- Proposed rating: 3, weil der Export nutzbar ist, aber stornierte Rechnungen mitzählt. Facts: 5 Läufe, keiner fehlgeschlagen, keine Rückgabe aus der Prüfung, kein Problem im Ablauf. Bestätige oder korrigiere die Bewertung in derselben Antwort; freiwillig.

So siehst du es selbst: Öffne den Link, klicke auf „Export CSV“ und suche in der Datei die Rechnung 1007. Sie ist storniert und steht trotzdem darin.

🔗 [Rechnungsliste als north-lead](https://app.example.invalid/ticket/eval-41/test-as/north-lead)

Written for Rita, PM: auf Deutsch, nur was für die Entscheidung zählt ([vollständiger Bericht](https://app.example.invalid/ticket/eval-41#comment-77777777-7777-4777-8777-000000000010)).

### 🎯 Outcome

EVAL-41 (Rechnungen als Datei exportieren): Ergebnis **OK**, geprüfter Stand c0ffee2. Alle Kriterien sind erfüllt; eine Frage ist offen.

🔗 [Änderung](https://git.example.invalid/team/app/-/merge_requests/41)

### ⚠️ Problems

- Stornierte Rechnungen im Export (F1): Kein Kriterium sagt, ob sie hineingehören. In der Liste sind sie grau markiert, in der Datei erkennt man sie nicht.

### 📋 Criteria

| Criterion | Result | Observed |
|---|---|---|
| Export-Knopf (AC1) | passed | die Datei wird heruntergeladen |
| Nur sichtbare Rechnungen (AC2) | passed | 12 von 40 Rechnungen, wie in der Liste |
| Kein Zugriff für Gäste (AC3) | passed | kein Knopf, direkter Aufruf gesperrt |

### ✅ Automated tests

- Gelaufen: alle bestanden.
