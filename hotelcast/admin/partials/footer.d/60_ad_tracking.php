<?php
// 2.10.9 Ad tracking: a sign-up that lands in the panel (auto approval / e-mail code) still sends its "sign_up"
// browser event here, once, and only after cookie consent (core/AdTracking.php). Nothing else is tracked in the panel.
if (AdTracking::hasQueued()) {
    echo AdTracking::tags();
}
