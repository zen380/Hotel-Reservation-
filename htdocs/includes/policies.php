<?php
/** Public academic-project disclosures and shared policy presentation. No schema writes. */
const RESERVA_POLICY_VERSION = '2026-10-25';

function reservaPolicyEscape($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function reservaPolicyRules(): array {
    $hours=max(0,(int)CANCEL_POLICY_HOURS);
    $rate=max(0,min(1,(float)DOWNPAYMENT_RATE));
    return ['hours'=>$hours,'rate'=>$rate,'percent'=>rtrim(rtrim(number_format($rate*100,2,'.',''),'0'),'.'),
        'check_in'=>defined('CHECKIN_TIME')?CHECKIN_TIME:'14:00','check_out'=>defined('CHECKOUT_TIME')?CHECKOUT_TIME:'12:00'];
}
function reservaCancellationSummary(): string {
    $r=reservaPolicyRules();
    if(!$r['hours']||!$r['rate'])return 'Before scheduled check-in, the current demo settings apply no standard late-cancellation charge. Refund requests require administrator review.';
    return "Confirmed bookings cancelled more than {$r['hours']} hours before scheduled check-in have no standard cancellation charge. Within {$r['hours']} hours before check-in, the charge is {$r['percent']}% of the reservation total, not the amount paid. Refund requests require administrator review.";
}
function reservaPaymentDisclosure(): array {
    return ['title'=>'Front-desk payment only','text'=>'Online payment processing is disabled in this copy. Contact hotel staff to arrange payment.'];
}
/** Read-only estimate for the existing refund review UI; historical charges take precedence. */
function reservaCancellationAssessment(array $booking, float $paid, DateTimeImmutable $requested): array {
    $rules=reservaPolicyRules();$zone=new DateTimeZone('Asia/Manila');
    try{
        $arrival=($booking['starts_at']??null)?:substr($booking['check_in']??'',0,10).' '.$rules['check_in'];
        if(!preg_match('/^\d{4}-\d{2}-\d{2}(?: |T)/',$arrival))throw new RuntimeException('Missing arrival.');
        $start=new DateTimeImmutable($arrival,$zone);
        $dateErrors=DateTimeImmutable::getLastErrors();
        if($dateErrors&&($dateErrors['warning_count']||$dateErrors['error_count']))throw new RuntimeException('Invalid arrival.');
    }
    catch(Throwable $e){return ['tone'=>'non-eligible','label'=>'Administrator review','amount'=>null,'text'=>'The scheduled arrival needs verification before an amount can be estimated.'];}
    $hours=($start->getTimestamp()-$requested->getTimestamp())/3600;
    if($hours<=0||in_array($booking['reservation_status']??$booking['status']??'',['checked_in','completed','checked_out'],true))
        return ['tone'=>'non-eligible','label'=>'Administrator review','amount'=>null,'text'=>'Arrival has passed or the stay has started. No automatic refund is promised; review the payment and stay history.'];
    $fee=0.0;$status=$booking['reservation_status']??$booking['status']??'';
    if($status==='cancelled'&&isset($booking['cancellation_fee']))$fee=max(0,(float)$booking['cancellation_fee']);
    elseif($status==='confirmed'&&$hours<=$rules['hours'])$fee=round(max(0,(float)$booking['total_amount'])*$rules['rate'],2);
    return ['tone'=>$fee>0?'eligible-50':'eligible-100','label'=>'Estimated refund for review','amount'=>round(max(0,$paid-$fee),2),
        'text'=>$fee>0?'The cancellation charge is based on the reservation total and is deducted from the linked payment. This is an estimate; verify prior refunds and adjustments.':'No standard cancellation charge applies to this request. Verify the linked payment, prior refunds and adjustments before approval.'];
}
function reservaPolicyTitles(): array { return ['privacy'=>'Privacy Notice','cookies'=>'Cookies & Site Data','terms'=>'Demo Booking Terms','cancellation-refunds'=>'Cancellation & Refunds']; }
function reservaPolicyUrl(string $base,string $slug=''): string {
    if($slug!==''&&!array_key_exists($slug,reservaPolicyTitles()))throw new InvalidArgumentException('Unknown policy.');
    return $base.'policies/'.($slug!==''?$slug.'/':'');
}
function reservaPolicyAssets(string $base=''): void {
    static $loaded=false;if($loaded)return;$loaded=true;
    echo '<link rel="stylesheet" href="'.reservaPolicyEscape($base).'assets/css/policies.css?v=2">';
}
function reservaPolicyLinks(string $base='',bool $newTab=false): void {
    reservaPolicyAssets($base);echo '<nav class="rp-scope rp-links" aria-label="Policies">';
    foreach(['privacy'=>'Privacy','cookies'=>'Cookies','terms'=>'Terms','cancellation-refunds'=>'Cancellation & refunds'] as $slug=>$title)echo '<a href="'.reservaPolicyEscape(reservaPolicyUrl($base,$slug)).'"'.($newTab?' target="_blank" rel="noopener"':'').'>'.reservaPolicyEscape($title).'</a>';
    echo '</nav>';
}
function reservaPolicyDocuments(): array {
    $r=reservaPolicyRules();$summary=reservaCancellationSummary();
    return [
    'privacy'=>['title'=>'Privacy Notice','intro'=>'How information is used in the RESERVA academic hotel-booking project. Use sample data whenever possible.', 'sections'=>[
        ['id'=>'project','title'=>'Who this notice covers','paragraphs'=>['RESERVA is an academic demonstration maintained by the project team. This notice covers visitors, test guests and administrators who use this installation. School/demo status does not make real personal information public or disposable. Contact the project team using the contact details published on the website.']],
        ['id'=>'information','title'=>'Information the project handles','bullets'=>['Account name, email address and a password hash for password-based accounts.','Profile details you choose to add, such as phone, birthday, address, country and avatar. Use fictional details for testing.','Reservation dates, guest counts, room selections, discounts, requests, reviews and information you enter in notes.','Payment amounts, methods, status and invoice identifiers. Payments in this copy are arranged at the front desk.','Sign-in records, IP addresses, device/browser information and operational logs used for authentication, troubleshooting and evaluation.']],
        ['id'=>'purpose','title'=>'Why information is used','paragraphs'=>['Information supports sign-in, booking demonstrations, confirmations, service requests, payment/refund workflow testing, account management and project evaluation. Necessary account and booking processing is separate from optional profile information. Do not place real identity documents, health details or payment credentials in free-text fields.']],
        ['id'=>'sharing','title'=>'Project access and external services','paragraphs'=>['Authorized project administrators can view information needed for the demonstrated workflows. Email delivery and online payment processing are disabled in this copy.']],
        ['id'=>'retention','title'=>'Retention and account deletion','paragraphs'=>['This release does not run a scheduled automatic purge. Data remain until removed or anonymized through the existing account tools or project-administrator cleanup. Ask the project team about evaluation cleanup before entering real information.','Deleting a guest account anonymizes its main profile and removes selected account/sign-in records. It does not erase every historical booking, payment, notification or operational record. Active stays and unfinished refunds must be resolved before account deletion. Access to retained records remains restricted.']],
        ['id'=>'choices','title'=>'Your choices and requests','paragraphs'=>['Review and correct available profile fields in My Profile. You may ask the project team for access, correction, deletion or an explanation of processing and retention. Requests may need identity verification; do not email a password or complete card details. You may also raise privacy concerns with the Philippine National Privacy Commission.']],
    ]],
    'cookies'=>['title'=>'Cookies & Site Data','intro'=>'What this application stores in your browser, and when external services are contacted.', 'sections'=>[
        ['id'=>'functional','title'=>'Functional cookies','table'=>['head'=>['Item','Purpose','Lifetime'],'rows'=>[
            ['PHP session cookie (server-configured name)','Keeps sign-in and booking/session state associated with your browser.','According to browser and server session settings.'],
           
        ]]],
        ['id'=>'storage','title'=>'Browser storage','table'=>['head'=>['Storage key','Purpose','Lifetime'],'rows'=>[
            ['reserva_theme','Guest Light / Dark / System preference.','Until changed or browser storage is cleared.'],
            ['reserva_admin_theme','Separate administrator appearance preference.','Until changed or browser storage is cleared.'],
            ['reserva_tour_completed','Remembers completion of the site tour.','Until browser storage is cleared.'],
            ['reserva_admin_view:<page> (session storage)','Restores selected admin filters and scroll context after an update.','Tab/session storage; consumed when the view is restored.'],
        ]]],
        ['id'=>'external','title'=>'External services','paragraphs'=>['This copy does not intentionally connect to external sign-in, payment, map, or email providers. The hosting provider may still receive ordinary web requests and server logs.','The application source reviewed for this release does not intentionally configure advertising pixels or optional analytics tracking.']],
        ['id'=>'control','title'=>'Manage site data','paragraphs'=>['Use the appearance controls to change your theme. You can clear cookies and local/session storage in your browser’s site settings. Clearing session cookies can sign you out; clearing preferences resets appearance and tour choices.','There is no Accept all banner in this release. If optional tracking is added later, its notice and controls must be updated before use.']],
    ]],
    'terms'=>['title'=>'Demo Booking Terms','intro'=>'Rules for using RESERVA as a school project, not a commercial accommodation contract.', 'sections'=>[
        ['id'=>'academic','title'=>'Academic purpose','paragraphs'=>['RESERVA demonstrates hotel-room discovery, reservations, guest services and administrative workflows for academic evaluation. Rooms, prices, availability, confirmations and receipts shown in the demonstration do not guarantee a real hotel stay. Use sample identities and test data.']],
        ['id'=>'accounts','title'=>'Accounts and acceptable use','bullets'=>['Use an account you control; do not impersonate another person or publish someone else’s information.','Keep sign-in details private and sign out of shared devices.','Do not upload sensitive real documents or put passwords, card numbers or medical details in notes.','Do not attempt unauthorized access, disrupt the project or submit harmful or abusive content.']],
        ['id'=>'booking','title'=>'Demonstration stays','paragraphs'=>["The configured overnight check-in time is {$r['check_in']} and check-out time is {$r['check_out']} (Asia/Manila). Availability is checked for the selected interval and can change before a booking is finalized.",'Online reservations are for overnight stays. Hourly short stays are front-desk/walk-in workflows; administrators set room-type hourly rates and staff choose the duration. Discounts depend on the eligibility and verification shown in the booking flow.']],
        ['id'=>'payment','title'=>'Payment demonstrations','paragraphs'=>['Ask the project administrator to confirm the configured payment mode before checkout. An internal simulation and a provider sandbox are different from a live external gateway. Do not enter real payment credentials or make a real payment for a classroom exercise.','A recorded payment, receipt, pending refund or notification demonstrates a system workflow; it is not evidence that a commercial hotel service or bank transfer has been supplied.']],
        ['id'=>'cancellation','title'=>'Cancellation and refunds','paragraphs'=>[$summary,'Read Cancellation & Refunds before submitting a booking. A request or estimate is not approval. The project administrator reviews the recorded payment and stay history.']],
        ['id'=>'updates','title'=>'Questions and changes','paragraphs'=>['Contact the project team through the website contact details for help with demonstration data or workflow problems. Policies carry an update date/version. Review the current booking terms when submitting a new reservation. If this project later operates commercially, the operator must review and replace the academic terms before doing so.']],
    ]],
    'cancellation-refunds'=>['title'=>'Cancellation & Refunds','intro'=>'The configured cancellation rules used for this academic demonstration. Refund requests remain subject to review.', 'sections'=>[
        ['id'=>'window','title'=>'Cancellation window','paragraphs'=>[$summary,'The cutoff is measured against the scheduled arrival timestamp in Asia/Manila. Exactly at the cutoff is inside the late-cancellation window. The displayed refund-review estimate is not a promise of payment.']],
        ['id'=>'charge','title'=>'How the charge is calculated','paragraphs'=>[($r['hours']&&$r['rate'])?"For a confirmed booking cancelled within the pre-arrival window, the standard charge is {$r['percent']}% of the reservation total. It is not {$r['percent']}% of the deposit. A late charge can therefore use up the entire deposit.":'The current settings apply no standard pre-arrival late-cancellation charge. Any refund still requires review of the recorded payments.','An estimated refund against a payment is the verified payment less the applicable cancellation charge, with a minimum of zero. Administrators must account for earlier refunds, multiple payments and corrections before approving anything. Unpaid pending holds do not create money to refund.']],
        ['id'=>'request','title'=>'How to request cancellation or review','bullets'=>['Open My Bookings and locate your reservation.','Use the available cancellation or refund-request action and provide a clear reason.','Keep the booking and payment reference. Do not submit another payment to resolve a refund question.','Track the request status. Contact the project team if the action is unavailable or the recorded amount appears incorrect.']],
        ['id'=>'arrival','title'=>'After arrival and exceptional cases','paragraphs'=>['Requests made on or after scheduled arrival, started/completed stays, no-shows and disputed records require administrator review. No automatic refund is promised.','Duplicate, failed or incorrect payment records and a project-side cancellation are reviewed separately. This demo policy does not authorize retaining a real mistaken payment or override applicable rights.']],
        ['id'=>'processing','title'=>'Statuses and timing','paragraphs'=>['Pending means a request was recorded; approved or processed is a later workflow state. Those labels do not, by themselves, prove that an external provider returned money.','The academic project does not promise a banking refund deadline. If an external payment actually occurred, contact the project administrator and provider with the reference; do not rely on a simulated completion status.']],
        ['id'=>'settings','title'=>'Current settings','paragraphs'=>["Cancellation cutoff: {$r['hours']} hours before scheduled arrival. Late charge rate: {$r['percent']}% of the reservation total. The configured check-in time is {$r['check_in']} (Asia/Manila).",'Existing recorded cancellation charges remain part of the reservation history. A later policy/settings change is not an instruction to silently recalculate past transactions.']],
    ]],
    ];
}
