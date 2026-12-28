<?php
global $session;
if ($this->owner->name == 'panel') {
    $out['CONTROLPANEL'] = 1;
}

if ($this->mode == 'runScenario' && !empty(strip_tags($this->id))) {
    $this->runScenario(strip_tags($this->id));
}

if ($this->mode == 'delScenario' && !empty(strip_tags($this->id))) {
    $this->delScenario(strip_tags($this->id));
}

$data = $this->apiRequest('https://iot.quasar.yandex.ru/m/user/scenarios');

if (is_array($data['scenarios'])) {
    foreach ($data["scenarios"] as $key => $scenarios) {
        $data["scenarios"][$key] = array_change_key_case($scenarios, CASE_UPPER);
        if (strpos($scenarios['name'], 'мжд ') !== false) {
            $data["scenarios"][$key]['CLOUDSCENARIO'] = 1;
        } else {
            $data["scenarios"][$key]['CLOUDSCENARIO'] = 0;
        }
        if ($scenarios['is_active']) {
            $data["scenarios"][$key]['IS_ACTIVE'] = $this->t('YADEVICES_SCENARIO_ACTIVE', 'Active');
        } else {
            $data["scenarios"][$key]['IS_ACTIVE'] = $this->t('YADEVICES_SCENARIO_INACTIVE', 'Disabled');
        }

		$allowDevice = '';
        foreach ($scenarios["devices"] as $devices) {
            $allowDevice .= $devices . ', ';
        }
        $data["scenarios"][$key]['ALLOWDEVICES'] = substr($allowDevice, 0, -2);
        $allowDevice = '';
    }
    $out['RESULT'] = $data["scenarios"];
}

if (isset($data["onetime_scenarios"]) && is_array($data["onetime_scenarios"])) {
    foreach ($data["onetime_scenarios"] as $onetimekey => $onetimescenarios) {
        $data["onetime_scenarios"][$onetimekey] = array_change_key_case($onetimescenarios, CASE_UPPER);

        if ($onetimescenarios["current_timer_value"]) {
            $data["onetime_scenarios"][$onetimekey]['SCHEDULED_TIME_HUMAN'] = date('d.m.Y H:i:s', time() + $onetimescenarios['current_timer_value']);
        }
    }
    $out['RESULT_TIMER'] = $data["onetime_scenarios"];
}

