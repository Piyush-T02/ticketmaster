<?php
ini_set('max_execution_time', 3600); //0=NOLIMIT
ini_set("error_reporting", "true");
error_reporting(E_ALL);

require_once(realpath(dirname(__FILE__) . "/../../../config.php"));
require_once(CLASSES_PATH . "/settings.class.php");

define('NL', "\n");
define('DEBUG', 1);
define('FILE_LOG', 0);
define('MAX_SUCCESS_CALLS', 5000);

$city = null;
$cursor = 0;
$cities_count = 0;
$success_calls = array();
$sleep_seconds = 0;
$current_page_number = 0;
$next_page_url = 0;

$psw = Configurations::get_value('ticketmaster.psw');
$psw = json_decode($psw, true);

$name = 'TicketMaster';
print_debug($name, array("psw" => $psw, "config" => $api_config), 1);


$csvfile_read_path = 'fetched_ids.csv';
//$ids_write_csv_file = fopen($csvfile_read_path,"w");
$ids_write_csv_file = fopen("logs.txt", "a") or die("Unable to open file!");

$countries = array("US","UK","CA", "AE","FR","DE", "BE", "AU", "SG"); //"BE", "BR", "DE", "GE", "FR", "GR", "AE", "UA"
foreach ($countries as $country) {
    print_debug("\n\nProcessing --> ", $country, 1);
    
    $psw['current_country'] = $country;
    $params = array(
        'apikey' => "KfwQ6e61iHNALxEOBId68G21GVaugDyT",
        'countryCode' => $country,
        'size' => 200
    );

    $time = strtotime('+15 day', strtotime(date('Y-m-d')));
    $time = gmdate("Y-m-d\TH:i:s\Z",$time);
    $params['startDateTime'] =  '2023-08-21T00:00:00Z';//$time; //2021-12-30T00:00:00Z

    $time = strtotime('+1 month', strtotime(date('Y-m-d')));
    $time = gmdate("Y-m-d\TH:i:s\Z",$time);
    $params['endDateTime'] =  '2023-08-30T00:00:00Z';//$time; // 2021-12-30T00:00:00Z
        
    /*print_r($params);
    exit(0);*/
    $psw['current_country'] = $country;
    get_events_from_ticketmaster($psw, $params);
    //Configurations::set_value("ticketmaster.psw", json_encode($psw));
}

//Configurations::set_value("ticketmaster.psw", json_encode($psw));
fclose($ids_write_csv_file);
print_debug("Status", "Process finished", 1);
die();
//main body - ends


function get_events_from_ticketmaster($psw, $params){
    global $ids_write_csv_file;
    try {
        if ($psw && $psw['next_page_url']) {
            echo "url is present next\n\n";
            $pass_url = "http://app.ticketmaster.com" . $psw['next_page_url'] . "&apikey=" . $params['apikey'];
            $result = fetch_events_from_ticketmaster_url($pass_url);
        }else
            $result = fetch_events_from_ticketmaster($params);
        //$result = fetch_events_from_ticketmaster($params);
        
        /*echo "<pre>";
        print_r(array($result['_links'])) ;  //$result
        exit(0);*/

        if (isset($result['_embedded']['events'])) {
            $events = $result['_embedded']['events'];
        }else{
            print_debug("No Events Found ", $params['countryCode'], 1, 'red');
            return true;
        }

        if (isset($result['_links']['next']) && $result['_links']['next']['href']) {
            $next_page_url = $result['_links']['next']['href'];
             echo "{$country} -----> next page url is -> ". $next_page_url . "\n";
            $psw['next_page_url'] = $next_page_url;     
        }else{
            $psw['next_page_url'] = "";
        }

        if (isset($result['page'])) {
            $current_page_number = $result['page']['number'];
            $psw['current_page_number'] = $current_page_number;
        }else{
            $psw['current_page_number'] = 0;
        }
        // print_r($psw);
        // exit(0);
        if (isset($result['errors'][0]['status']) && $result['errors'][0]['status'] == 400) {
            $tca_slack_obj = array('message' =>  '400 : Script CA Stopped', 'params' => json_encode($params), 'response' => json_encode($result));
            die();
            exit(0);
        }
        //Configurations::set_value("ticketmaster.psw", json_encode($psw));
        //print_debug("{$country} Events count is ", count($events), 1);
        
        if($events) {
            foreach ($events as $obj) {
                if (isset($obj['id'])) {
                    print_debug("Writing event id to ", $obj['id'], 1);
                    fwrite($ids_write_csv_file,  $obj['id'] . "\n");
                    //fputcsv($ids_write_csv_file, explode(',',$obj['id']));
                }
            }
        }
        if(isset($result['_links']['last'])){
            print_debug("No Events Found ", $result['_links']['last']['href'], 1, 'green');
        }

        if (!empty($psw['next_page_url'])) {
            sleep(5);
            get_events_from_ticketmaster($psw, $params);
        }else{
            echo "\n finising....next page is not present";
        }
    } catch (Exception $e) {
    }
}
//Functions starts
function print_debug($label,$value,$print_always, $style = "off") {
    if($print_always==1 || DEBUG==1) { 
        style_text($style);
        echo "$label -> "; print_r($value); 
        style_text("off");
        echo NL; 
    }
}

function print_separator() {
    style_text("blue_bg");
    echo "----------------------------------------------";
    style_text("off");
    echo NL;
}

function style_text($code) {
    $codes = array(
        "off"        => 0,
        "bold"       => 1,
        "italic"     => 3,
        "underline"  => 4,
        "blink"      => 5,
        "inverse"    => 7,
        "hidden"     => 8,
        "black"      => 30,
        "red"        => 31,
        "green"      => 32,
        "yellow"     => 33,
        "blue"       => 34,
        "magenta"    => 35,
        "cyan"       => 36,
        "white"      => 37,
        "black_bg"   => 40,
        "red_bg"     => 41,
        "green_bg"   => 42,
        "yellow_bg"  => 43,
        "blue_bg"    => 44,
        "magenta_bg" => 45,
        "cyan_bg"    => 46,
        "white_bg"   => 47
    );
    echo "\033[" . $codes[$code] . "m";
}

function fetch_event_deta_from_ticket_url($params, $timeout=3) {
    try{
        $apibase = "https://us-east1-image-upload-224812.cloudfunctions.net/metafetch?url=";

        $ch = curl_init(); 
        
        curl_setopt($ch, CURLOPT_URL, $apibase.$params['ticket_url']); 
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
        
        $response = json_decode(curl_exec($ch), true);
        $err = curl_error($ch);

        curl_close($ch);
    }catch(Exception $ex){}

    if ($err) { 
        log_ticket_data($params, 'failure');
        return false; 
    } else { 
        return $response; 
    }
}


function fetch_events_from_ticketmaster($params) {
    $result = array('events' => array(), 'has_more_events' => 0);

    $curl = curl_init();
    $apibase = "http://app.ticketmaster.com/discovery/v2/events.json";

    $url = urldecode($apibase.'?'.http_build_query($params));

    //$url = "https://app.ticketmaster.com/discovery/v2/events?apikey=GFG4iGtSTx8mEaYjQX97TwqFwwjGRQUc&latlong=51.0932850000,4.3733500000&locale=*&size=1";
    echo " -------> fetching url is -> " . $url . "\n";

    curl_setopt_array($curl, array(
      CURLOPT_URL => $url,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_ENCODING => "",
      CURLOPT_MAXREDIRS => 10,
      CURLOPT_TIMEOUT => 30,
      CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
      CURLOPT_CUSTOMREQUEST => "GET"
    ));

    $response = json_decode(curl_exec($curl), true);

    $err = curl_error($curl);

    curl_close($curl);

    if ($err) {
      echo "cURL Error #:" . $err;
      return false;
    } else {
      return $response;
    }
}

function fetch_events_from_ticketmaster_url($url) {
    $result = array('events' => array(), 'has_more_events' => 0);

    $curl = curl_init();

    //$url = "https://app.ticketmaster.com/discovery/v2/events?apikey=GFG4iGtSTx8mEaYjQX97TwqFwwjGRQUc&latlong=51.0932850000,4.3733500000&locale=*&size=1";
    echo " -------> fetching url is -> " . $url . "\n";
    curl_setopt_array($curl, array(
      CURLOPT_URL => $url,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_ENCODING => "",
      CURLOPT_MAXREDIRS => 10,
      CURLOPT_TIMEOUT => 30,
      CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
      CURLOPT_CUSTOMREQUEST => "GET"
    ));

    $response = json_decode(curl_exec($curl), true);

    $err = curl_error($curl);

    curl_close($curl);

    if ($err) {
      echo "cURL Error #:" . $err;
      return false;
    } else {
      return $response;
    }
}
