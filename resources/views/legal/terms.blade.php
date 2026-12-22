@extends('layouts.legal')

@section('title', 'Terms & Conditions')

@php
    $org = config('trilock.organization')
        ? e(config('trilock.organization'))
        : '<span class="placeholder">[school name - set TRILOCK_ORGANIZATION]</span>';
    $contact = config('trilock.privacy_contact')
        ? '<a href="mailto:'.e(config('trilock.privacy_contact')).'">'.e(config('trilock.privacy_contact')).'</a>'
        : '<span class="placeholder">[contact - set TRILOCK_PRIVACY_CONTACT]</span>';
@endphp

@section('content')
    <p>
        These terms apply to everyone who uses TriLock, the computer-laboratory access-control system operated
        by {!! $org !!}: the web console, the faculty dashboard, and the RFID, fingerprint and PIN
        credentials used at the door. By registering, signing in or using a credential, you agree to these terms
        and to the <a href="{{ route('legal.privacy') }}">Privacy Policy</a>.
    </p>

    <h2>1. Who may use TriLock</h2>
    <ul>
        <li>The web console is for administrators. The faculty dashboard is for approved faculty members.</li>
        <li>Students and lab staff use only the credentials issued to them at the door; they do not get web accounts.</li>
        <li>A faculty member who registers can't sign in until they have verified their email address and an administrator has approved the account. Registration details must be true and your own: an administrator checks them against school records.</li>
    </ul>

    <h2>2. Your account and credentials</h2>
    <ul>
        <li>Keep your password, PIN and RFID card to yourself. Never lend your card, share your PIN, or let someone else use your fingerprint to open the door.</li>
        <li>You are responsible for what is done with your account and credentials until you report them lost or compromised.</li>
        <li>Report a lost or stolen card, or a PIN or password someone else may know, to an administrator straight away so it can be disabled.</li>
        <li>Keep your email address current: password resets and security alerts are sent to it.</li>
    </ul>

    <h2>3. Acceptable use</h2>
    <p>You must not:</p>
    <ul>
        <li>let people into the laboratory who are not authorised, including by holding the door open for them;</li>
        <li>unlock the door remotely unless you are authorised to and someone with a legitimate reason is at the door;</li>
        <li>try to get around the lock, the cameras or the system's security, use someone else's account or credentials, or copy or clone a card;</li>
        <li>tamper with, damage or disconnect the lock, sensors, camera or network equipment;</li>
        <li>try to access information or functions your account is not meant to have.</li>
    </ul>

    <h2>4. Monitoring</h2>
    <p>
        Every attempt to open the door is recorded, and a camera may photograph the person at the door.
        Remote unlocks are recorded under the name of the person who requested them, with their IP address.
        These records are the laboratory's security log and may be used to investigate incidents and enforce
        school rules. The <a href="{{ route('legal.privacy') }}">Privacy Policy</a> explains this in detail.
    </p>

    <h2>5. Suspension and removal</h2>
    <p>
        Administrators may suspend, disable or remove any account or credential, for example when someone
        leaves the school, a card is lost, or these terms are broken. Misuse may also be dealt with under
        school rules and the law.
    </p>

    <h2>6. Availability</h2>
    <p>
        We aim to keep TriLock working, but it depends on power, the network and third-party services, and it
        can fail. The lock keeps working offline for people whose credentials it already holds, but the web
        console and remote unlock need a connection. Follow the school's backup procedure for opening the
        laboratory when the system is unavailable. TriLock is provided "as is", without guarantees of
        uninterrupted or error-free operation, to the extent the law allows.
    </p>

    <h2>7. Changes to these terms</h2>
    <p>We may update these terms. The "last updated" date at the top shows the current version; continuing to use TriLock after a change means you accept the updated terms.</p>

    <h2>8. Contact</h2>
    <p>Questions about these terms: {!! $contact !!}.</p>
@endsection
