# Handover: νέα APK με το Back

Για τον υπολογιστή που έχει τα κλειδιά υπογραφής (`C:\Users\theo\Desktop\VolunteerOps\android-release-keys\`).

## Τι έγινε ήδη (v3.554.0)

- **Web:** το Back ρωτάει «Θέλετε να βγείτε;» (`assets/js/exit-guard.js`). Ενεργεί με το ανέβασμα του site.
- **Guest:** το κινητό θυμάται τον guest όσο είναι ανοιχτή η αποστολή. Η αποσύνδεση ρωτάει πρώτα.
- **Android, μόνο ο κώδικας:** `installBackHandler()` στα δύο `MainActivity.java`. **Δεν έχει γίνει ούτε compile.** Ώσπου να βγουν νέα APK, οι εγκατεστημένες εφαρμογές κλείνουν με το Back όπως πριν.

## Τι μένει: δύο νέα APK

| | ΕΠΙΔΡΑΣΙΣ | Εθελοντές Σε Δράση |
|---|---|---|
| Φάκελος | `mobile-app` | `mobile-app-yphresies` |
| versionCode | 28 → **29** | 27 → **28** |
| versionName | 1.1.25 → **1.1.26** | 1.0.26 → **1.0.27** |
| Αρχείο | `assets/downloads/epidrasis-1.1.26.apk` | `assets/downloads/yphresies-1.0.27.apk` |

Χρειάζονται JDK 21 και Android SDK 36.

1. Πάρε τον κώδικα:

```powershell
git pull
```

2. Άλλαξε `versionCode` και `versionName` στα δύο `android/app/build.gradle`.

3. Χτίσε την πρώτη εφαρμογή. Το `npm ci` περνάει και τα patches του Capacitor.

```powershell
cd mobile-app
npm ci
npx cap sync android
cd android
.\gradlew.bat assembleRelease
```

4. Το ίδιο στο `mobile-app-yphresies`.

5. Έλεγξε ότι το APK βγήκε υπογεγραμμένο. Αν λείπει το αρχείο των κλειδιών, το build **δεν** αποτυγχάνει: βγάζει `app-release-unsigned.apk`. Σωστό όνομα είναι το `app/build/outputs/apk/release/app-release.apk`.

6. Αντίγραψε τα δύο APK στο `assets/downloads/` με τα ονόματα του πίνακα και σβήσε τα παλιά (`git rm`).

7. Στο `config.php`: οι δύο `version` στο `ANDROID_APPS` και το `ANDROID_APK_VERSION` (`1.1.26`).

8. Νέα έκδοση της εφαρμογής: `APP_VERSION` στο `config.php`, `CACHE_VERSION` στο `sw.js`, γραμμή στο `CHANGELOG.md`. Μετά commit και push.

## Δοκιμή σε κινητό

- Back από εσωτερική σελίδα: γυρίζει μία σελίδα.
- Back στην αρχική σελίδα και στο Action Room: ρωτάει.
- «Παραμονή»: μένεις. «Έξοδος»: πάει στο παρασκήνιο, και το GPS συνεχίζει να στέλνει.
- Back δύο φορές γρήγορα: δεν ανοίγει δεύτερο παράθυρο.
- Ενημέρωση πάνω από την παλιά εγκατάσταση: περνάει χωρίς απεγκατάσταση (ίδιο κλειδί).
