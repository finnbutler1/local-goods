// Makes a scratch login's sessions look older on the server (ADR 0056), so a browser test sees the
// real 30 minutes and 12 hours without waiting for them. It reads and writes only the scratch
// SQLite file, with the scratch APP_KEY; the app itself has no setting that shortens the times.
import { spawnSync } from 'node:child_process';
import { join, resolve } from 'node:path';

/** Moves "last active" and "signed in" back by these many seconds in every session of this email. */
export function ageSession(email, { active = 0, signedIn = 0 }) {
    const run = spawnSync('php', ['-r', `
        require 'vendor/autoload.php';
        [, $file, $email, $active, $signedIn] = $argv;
        $box = new Illuminate\\Encryption\\Encrypter(base64_decode(substr(getenv('E2E_APP_KEY'), 7)), 'AES-256-CBC');
        $db = new PDO('sqlite:'.$file); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('pragma busy_timeout = 5000');
        $rows = $db->prepare('select sessions.id, payload from sessions join users on users.id = user_id where email = ?'); $rows->execute([$email]);
        $done = 0;
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $data = json_decode($box->decrypt(base64_decode($row['payload'])), true, flags: JSON_THROW_ON_ERROR);
            if (! isset($data['staff_active_at'])) continue;
            $data['staff_active_at'] -= (int) $active; $data['staff_signed_in_at'] -= (int) $signedIn;
            $db->prepare('update sessions set payload = ? where id = ?')->execute([base64_encode($box->encrypt(json_encode($data))), $row['id']]);
            $done++;
        }
        echo $done;
    `, join(process.env.E2E_SCRATCH_DIR, 'db.sqlite'), email, String(active), String(signedIn)], { cwd: resolve(import.meta.dirname, '../..'), encoding: 'utf8' });
    if (run.status !== 0 || Number(run.stdout) < 1) throw new Error(`No session was made older:\n${run.stderr}${run.stdout}`);
}
