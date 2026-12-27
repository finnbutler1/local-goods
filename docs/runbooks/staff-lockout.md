# Locked out of a staff account

Two-step sign-in is required for staff (ADR 0056). This is how to get back in. Every path here is tested by
`StaffLockoutRecoveryTest`.

## Before you ever need it

- Save the recovery codes in two places, at least one of them not on the phone that makes the codes.
- The AWS sign-in is the last key. Give it a second sign-in device, and keep its own recovery codes elsewhere too.
- Try the dry run below once. It changes nothing.

## Only the phone is lost

1. Log in with your password, then choose **Use a recovery code instead**.
2. Open **Your account**, then **Two-step sign-in**, then **Move to a new phone**. Type your password and another unused
   recovery code.
3. Add the new phone on the setup page, and save the new recovery codes. The old ones no longer work.

## The phone and the recovery codes are lost

1. For someone else's account, first make sure outside the app that it is really them asking.
2. In the AWS console, open **Systems Manager**, then **Session Manager**, and start a session on the Beanstalk server.
3. Run this. It is a dry run: it names the account and changes nothing.

   ```
   sudo /var/app/current/scripts/artisan-as-webapp.sh auth:disable-two-step <email>
   ```

4. Check the account it names. Then run it again with `--apply`. Two-step goes off for that account only, its open
   sessions end, and it is written in the audit log. For a platform admin an alert email goes out within about 5 minutes.
5. Log in with the password. The setup page opens: add the new phone and save the new codes.

It refuses the shared demo logins and judges.

## The platform admin's password is lost too

1. In the Beanstalk console, set a new value for `DEMO_PASSWORD_PLATFORM_ADMIN` and apply it. Applying it sets the
   password.
2. Then follow the steps above.

Other staff use **Forgot password?** on the login page.

## Never

- Never change `APP_KEY`: it would make every stored two-step key and recovery code unreadable.
- Never edit the two-step columns or the audit log in the database by hand.
