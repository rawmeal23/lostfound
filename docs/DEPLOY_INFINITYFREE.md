# Put the site on InfinityFree

Follow these steps in order. Nothing here costs money.

## 1. Create the hosting account and website
1. Sign up at infinityfree.com and create a hosting account (pick a free subdomain).
2. Open the control panel (it is called "Client Area", then "Control Panel").
3. Under **Software**, open **Select PHP Version** and choose **PHP 8.1 or newer** (the code needs 8.1+).

## 2. Create the database
1. In the control panel open **MySQL Databases**.
2. Create a database (for example `lostfound`). InfinityFree adds a prefix, so the full name looks like `if0_12345678_lostfound`.
3. Write down these four values, you need them in step 4:
   - MySQL Host Name (looks like `sql123.infinityfree.com`, it is NOT `localhost`)
   - MySQL DB Name
   - MySQL User Name
   - your account password

## 3. Import the tables
1. In **MySQL Databases** click **phpMyAdmin** next to your database (Admin button).
2. Click your database name on the left.
3. Open the **Import** tab, choose `sql/install_hosting.sql`, and click **Go**.
4. Do NOT import `schema.sql`, `seed.sql` or the `upgrade_*.sql` files on the hosting. `install_hosting.sql` already contains everything, and it adds no demo accounts.

## 4. Set the database login
1. In your project copy `config/config.local.example.php` and name the copy `config/config.local.php`.
2. Open it and fill in the four values from step 2.
3. This file is ignored by git, so your password never goes to GitHub.

## 5. Upload the files
1. Use FileZilla (FTP details are in the control panel under **FTP Details**) or the online file manager.
2. Upload the WHOLE project into the `htdocs` folder, so you get `htdocs/public`, `htdocs/src`, `htdocs/config`, `htdocs/uploads`, and so on. Include the hidden `.htaccess` files.
3. Delete the default `index2.html` that InfinityFree puts in `htdocs`, if it is there.
4. Open your address (for example `https://yourname.infinityfreeapp.com`). It sends you to `/public/`.

## 6. Make the admin account
1. Register a normal account on the site.
2. In phpMyAdmin open the **SQL** tab and run (use your own school ID):
   `UPDATE users SET role = 'admin' WHERE school_id = 'YOUR-SCHOOL-ID';`
3. Log out and log in again. The Admin link appears.
Never use the demo accounts from `seed.sql` on a public site: their password is known.

## 7. HTTPS
In the control panel open **Free SSL Certificates** and request one for your domain. It can take a few hours. After it works, use the `https://` address.

## If something goes wrong
- **White page or "500"**: set the PHP version again (step 1) and check that `config/config.local.php` has the right four values.
- **"Access denied for user"**: the host, name, user or password in `config.local.php` is wrong. Copy them again from MySQL Databases.
- **Photos do not upload**: in the file manager set the `uploads` folder permission to 755 (or 775).
- **Photos show a 500 error**: delete `uploads/.htaccess` (some hosts reject it), then ask for a safer alternative.
- **Pictures or styles missing**: file names are case sensitive on the server. Keep them exactly as in the project (`hero.jpg`, `logo.jpg`).
- InfinityFree limits how many requests per day a free site can handle; it is enough for a school project demo.
