# Switching production to multi-ward mode

A step-by-step checklist for moving the live site (cPanel shared hosting, no SSH)
from single-ward mode to one database per ward, chosen by subdomain.

The order keeps downtime to a few minutes. The site stays in single-ward mode
until step 9, and step 9 is a single `.env` change you can undo.

Throughout, `yourdomain.org` stands for your real domain. cPanel puts your account
prefix on database and user names (e.g. `cpuser_wm_control`), so use the full
names cPanel shows you.

## Before you start

1. **Pick your domain.** Decide the base domain the ward subdomains will live under.
2. **Generate two secrets on your Mac** and keep them in your password manager.
   - `APP_KEY`: `openssl rand -base64 32`
     **Losing it means every ward's database password has to be re-entered**, so back it up.
   - `PLATFORM_ADMIN_BOOTSTRAP_TOKEN`: `openssl rand -hex 32` (single-use)

## Deploy the code (no visible change yet)

3. **Deploy `main`** the usual way. Sign in to the current site and check it still
   works as before. This also activates the login lockout fix.

## Prepare in cPanel (nothing switches over yet)

4. **Control database.** Under MySQL Databases, create the database `wm_control` and
   a new user for it (e.g. `wmcontrol`) with a strong password. Add that user to that
   database with ALL PRIVILEGES. Don't add it to any ward's database.
5. **Your ward's MySQL user.** If your current app user is attached only to your
   ward's database, keep using it. Otherwise create a new user and add it to your
   existing ward database only. Either way it must not be attached to `wm_control`;
   the bootstrap page warns if it is.
6. **Subdomains.** Under Domains (or Subdomains), add `admin.yourdomain.org` and
   `kimberly1st.yourdomain.org`. **Change each one's document root to the app's
   existing folder.** cPanel defaults to a new empty folder, and that's the most
   likely thing to go wrong.
7. **Certificates.** Under SSL/TLS Status, run AutoSSL and wait until both
   subdomains show a valid certificate.
8. **Back up first.** Download a backup of your ward database from phpMyAdmin (Export).

## Switch to multi-ward (a few minutes of downtime starts here)

9. **Edit `.env` on the server.** Add these lines, keeping the existing `DB_*` lines
   for rollback:

   ```
   CONTROL_DB_NAME=cpuser_wm_control
   CONTROL_DB_USERNAME=cpuser_wmcontrol
   CONTROL_DB_PASSWORD=<step 4 password>
   APP_BASE_DOMAIN=yourdomain.org
   APP_KEY=<from step 2>
   PLATFORM_ADMIN_BOOTSTRAP_TOKEN=<from step 2>
   ```

   From this moment the old address shows "This ward isn't available".
10. **Run the bootstrap page.** Open `https://admin.yourdomain.org/bootstrap_control.php`, then:
    - Enter the bootstrap token, and choose your stake admin username and a
      password of 12+ characters.
    - For the ward, use address `kimberly1st`, your ward name and unit number, and
      your ward database's name, user and password from step 5.
    - Submit. The page then switches itself off.
11. **Remove the bootstrap token.** Delete the `PLATFORM_ADMIN_BOOTSTRAP_TOKEN` line from `.env`.
12. **Redirect the old address.** Under Domains, then Redirects, send the old address
    to `https://kimberly1st.yourdomain.org` so bookmarks keep working.

## Verify

13. **Your ward.** `https://kimberly1st.yourdomain.org` signs in, the nav shows your
    ward name, and your data is all there. Everyone has to sign in once more,
    because sessions now belong to a ward.
14. **The admin page.** `https://admin.yourdomain.org` signs you in and lists
    Kimberly 1st Ward as Active, with the right member count.
15. **Schema updates.** Click "Apply schema updates to all wards". It should say every
    ward is up to date, which creates the update-tracking table in your ward database.

## Before inviting a real ward

16. **Check for schema drift.** In phpMyAdmin, export your production ward database
    as Structure only (no data). New wards are built from `schema/ward_schema.sql`,
    which was generated from the local database, so diff the two and fix any gap
    with a migration in `schema/migrations/`.
17. **Run a test ward through the whole flow:**
    - In cPanel, create a database and its own user, attached only to that
      database, plus its subdomain with the same document root and AutoSSL.
    - In the Stake Admin page, click Add ward and open the setup link it gives you.
    - Create the account and sign in. Then upload an LCR PDF and link the account
      to its member record in Administration, then Users.
18. **Remove the test ward.** Disable it in the Stake Admin page, drop its database
    and user in cPanel, and delete its row from `wm_control.wards` in phpMyAdmin.
    The admin page has no delete button, on purpose.

## Rollback, at any point after step 9

- **Undo the switch:** comment out `CONTROL_DB_NAME` in `.env`. The app goes straight
  back to single-ward mode on your original database at the old address. Remove the
  redirect from step 12 too.
