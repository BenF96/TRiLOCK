@extends('layouts.legal')

@section('title', 'Privacy Policy')

@php
    // Operator + contact come from config (TRILOCK_ORGANIZATION / TRILOCK_PRIVACY_CONTACT);
    // a visible placeholder shows until they are set.
    $org = config('trilock.organization')
        ? e(config('trilock.organization'))
        : '<span class="placeholder">[school name - set TRILOCK_ORGANIZATION]</span>';
    $contact = config('trilock.privacy_contact')
        ? '<a href="mailto:'.e(config('trilock.privacy_contact')).'">'.e(config('trilock.privacy_contact')).'</a>'
        : '<span class="placeholder">[privacy contact - set TRILOCK_PRIVACY_CONTACT]</span>';
@endphp

@section('content')
    <p>
        TriLock is the access-control system for the computer laboratory, operated by {!! $org !!}
        ("we", "us"). This policy explains what personal information TriLock handles, why, who can see it,
        and the choices and rights you have. It covers the web console, the faculty dashboard and the
        door lock itself.
    </p>

    <h2>1. Information we collect</h2>
    <h3>Account details</h3>
    <ul>
        <li>Your name, employee or student ID, email address and role (administrator, faculty, student or lab technician).</li>
        <li>An optional profile photo, if one is uploaded.</li>
        <li>For web accounts (administrators and faculty): your password, stored only as a one-way hash that cannot be turned back into the password.</li>
        <li>For faculty who register themselves: when the email address was verified, when you agreed to these policies, and who approved or rejected the registration and when (with any reason given).</li>
    </ul>

    <h3>Door credentials</h3>
    <ul>
        <li><strong>RFID card:</strong> the card's identification number (UID).</li>
        <li><strong>Fingerprints:</strong> the fingerprint image and template are stored <strong>only on the sensor inside the lock</strong> and are never uploaded. The server keeps just the sensor slot number (for example "slot 7") linked to your account.</li>
        <li><strong>Keypad PIN:</strong> stored only as a one-way hash, never in readable form. So the lock can still work when the network is down, a separate hash of the PIN is also kept on the lock.</li>
    </ul>

    <h3>Access records</h3>
    <ul>
        <li>Every attempt to open the door, successful or not: who it was (if recognised), the date and time, which door, the method used (card, fingerprint, PIN) and the result, including why access was denied.</li>
        <li><strong>Camera snapshots:</strong> a camera at the door may photograph the person at the door when an attempt is made, granted or denied. Photos are linked to the access record.</li>
        <li>Remote unlocks requested from the web by administrators or faculty, recorded under the requester's name.</li>
        <li>Door events (opened, closed, locked, left open).</li>
    </ul>

    <h3>Technical information</h3>
    <ul>
        <li>Your IP address when you sign in, reset or change a password, or unlock the door remotely: used to limit repeated sign-in attempts and included in the security alert we email when a password is changed.</li>
        <li>Cookies that are strictly necessary for signing in: a session cookie, a security token against forged requests, and a "remember me" cookie only if you tick that box. TriLock uses <strong>no</strong> advertising or analytics cookies and no tracking.</li>
    </ul>

    <h2>2. Why we use it</h2>
    <ul>
        <li>To decide who may enter the laboratory, and to let the door open for authorised people.</li>
        <li>To keep a security record of who entered, when, and of failed or suspicious attempts, and to investigate incidents such as lost cards, damage or theft.</li>
        <li>To run accounts: verifying a registrant's email, approving faculty accounts, password resets and security alerts.</li>
        <li>To keep the system working and secure.</li>
    </ul>
    <p>We process this information because securing the laboratory and the equipment in it is a legitimate interest of the school, and, for faculty who register themselves, because you agree to it when you register. We do not use it for advertising, and we do not sell it.</p>

    <h2>3. Who can see it</h2>
    <ul>
        <li><strong>Administrators</strong> can see account details, credentials (card numbers and fingerprint slot numbers, never PINs or passwords), access records and camera snapshots.</li>
        <li><strong>Faculty</strong> can see door status and the history of their own remote unlocks, not other people's records.</li>
        <li><strong>Service providers</strong> that host and run TriLock for us, and only to do so:
            Render (web hosting), Supabase (database and photo storage) and Brevo (sending account emails).</li>
        <li><strong>Authorities</strong>, when the law requires us to disclose information.</li>
    </ul>

    <h2>4. Where it is stored</h2>
    <p>TriLock's data is held by the service providers above on servers that may be outside the Philippines (currently in Singapore). Fingerprint templates and a copy of the credentials the lock needs to work offline are stored on the lock itself.</p>

    <h2>5. How long we keep it</h2>
    <ul>
        <li>Account details and credentials are kept while your account exists. When an administrator deletes an account, its account details and credentials are deleted.</li>
        <li>Access records and camera snapshots are kept as the school's security record until an administrator deletes them. Records of a deleted account remain but are no longer linked to that person's name.</li>
        <li>Cards or fingerprints that are disabled stay on record until removed, so that past access records remain meaningful.</li>
    </ul>

    <h2>6. How we protect it</h2>
    <ul>
        <li>Passwords and PINs are stored only as one-way hashes; the website uses encrypted connections (HTTPS).</li>
        <li>Only administrators can see access records and credentials; faculty accounts must verify their email and be approved by an administrator before they can sign in.</li>
        <li>Repeated sign-in attempts are slowed down, links in emails are signed and expire, and you are emailed when your password or sign-in email changes.</li>
    </ul>
    <p>No system is perfectly secure. If we learn of a breach affecting your information, we will notify you and the authorities as the law requires.</p>

    <h2>7. Your rights</h2>
    <p>Under the Data Privacy Act of 2012 (Republic Act No. 10173) and other applicable law, you may:</p>
    <ul>
        <li>ask what information we hold about you and get a copy of it;</li>
        <li>have inaccurate information corrected;</li>
        <li>object to processing, or ask for information to be deleted or blocked, where the law allows (a door credential can't work without its record, so deleting it also removes your door access);</li>
        <li>withdraw consent you gave when registering, which closes your faculty account;</li>
        <li>complain to the National Privacy Commission.</li>
    </ul>
    <p>To use these rights, or for any question about this policy, contact {!! $contact !!}.</p>

    <h2>8. Changes to this policy</h2>
    <p>We may update this policy when TriLock or the law changes. The "last updated" date at the top shows the current version; significant changes will be announced to account holders.</p>
@endsection
