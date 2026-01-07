<?php
//exit(0);
ini_set('max_execution_time', 3600 * 6); //0=NOLIMIT
ini_set("error_reporting", "true");
// error_reporting(E_ALL);

require_once(realpath(dirname(__FILE__) . "/../../../config.php"));

require_once(CLASSES_PATH . "/settings.class.php");
require_once(CLASSES_PATH . "/event.class.php");
require_once(CLASSES_PATH . "/affiliates.class.php");
require_once(LIBRARY_PATH . "/functions.class.php");
require_once(LIBRARY_PATH . "/facebook.lib.php");
require_once(CLASSES_PATH . "/db.class.php");
require_once(LIBRARY_PATH . "/sqs.lib.php");

define('NL', "\n");
define('DEBUG', 1);
define('FILE_LOG', 0);
define('MAX_SUCCESS_CALLS', 1000);

$city = null;
$cursor = 0;
$cities_count = 0;
$success_calls = array();
$sleep_seconds = 0;
$current_page_number = 0;
$next_page_url = 0;
$supported_countries = array("US", "CA", "IE", "GB", "AU", "NZ", "MX", "AT", "BE", "DE", "DK", "ES", "FI", "NL", "NO", "PL", "SE", "CH", "CZ", "IT", "FR");
$categories_mapping = array('miscellaneous' => 'misc', 'sports' => 'sports', 'music' => 'music', 'arts & theatre' => 'theatre', 'undefined' => 'entertainment', 'film' => 'theatre,screening' );

$cityNotFoundList = fopen("citylist-notfounddata.txt", "a+") or die("Unable to open file!");
$psw = Configurations::get_value('ticketmaster_latlong.psw');
$psw = json_decode($psw, true);

$name = 'TicketMaster';
$affiliate = Affiliates::get_affiliate($name);
$api_config = Affiliates::$api_config[$name];
print_debug($name, array("psw" => $psw, "affiliate" => $affiliate, "config" => $api_config), 1);

//$psw['last_city_id'] = 0;
if (isset($psw['last_city_id']) && $psw['last_city_id'] > 105875) {
    $psw['last_city_id'] = 0;
}
echo "-------> last citie id is -> {$psw['last_city_id']} \n";
$cities = get_cities($psw['last_city_id']);
print_debug("Cities", count($cities), 1);

$aesqs = new AESQS(SQS::updateEvents);
$epsqs = new AESQS(SQS::eventPublishedTrigger);

$psw['next_page_url'] = 0;
$j = 0;
foreach ($cities as $city) {
    $psw['last_city_id'] = $city['id'];
    echo "\n in loop next last city id storing is -> " .  $psw['last_city_id'] . "\n";
    if (isset($city['country_code']) && $city['country_code'] !="" && in_array($city['country_code'], $supported_countries)) {
       echo "\n country is supporting by ticketmaster  -> {$city['query']}   \n";
    }else{
        echo "\n xxxxxx country is not supporting -> {$city['query']}  xxxxxx \n";
        continue;
    }
    Configurations::set_value("ticketmaster_latlong.psw", json_encode($psw));
    $psw['next_page_url'] = 0;
    
    print_debug("Processing", "\n" . $city['city'] . ", " . $city['region_code'] . ", " . $city['country'] .  "  -> " .  $city['latitude'] . ", " . $city['longitude'] . "\n", 1);
    $psw['latlong'] = $city['latitude'] . ", " . $city['longitude'];
    $params = array(
        'apikey' => $api_config['token'],
        'size' => 200
    );

    $params['latlong'] = $city['latitude'] . "," . $city['longitude'];
    $tca_slack_obj = array('Current city' =>  $city['id'] . ' -> ' . $city['city'] . " , " . $city['region_code'] . " , " . $city['country'] .  ", " . $city['latitude'] . ", " . $city['longitude']);
    Functions::slack_push("Latlong Scrapper Started",'ticketmaster_scrapper','Ticketmaster Importer', $tca_slack_obj);
   
    /*print_r(array($psw, $affiliate, $params));
    exit(0);*/
    get_events_from_ticketmaster($psw, $affiliate, $params);
    Configurations::set_value("ticketmaster_latlong.psw", json_encode($psw));
}

Configurations::set_value("ticketmaster_latlong.psw", json_encode($psw));
Functions::slack_push("Script Finished",'ticketmaster_scrapper','Ticketmaster Importer', array('last city id' => $psw['last_city_id']));
print_debug("Status", "Process finished", 1);
die();
//main body - ends


function get_events_from_ticketmaster($psw, $affiliate, $params){
    global $aesqs;
    global $epsqs;
    try {
       /* print_r($psw);
        print_r($affiliate);
        print_r($params);
        exit(0);*/
        if ($psw && $psw['next_page_url']) {
            echo "url is present next\n\n";
            $pass_url = "http://app.ticketmaster.com" . $psw['next_page_url'] . "&apikey=" . $params['apikey'];
            $result = fetch_events_from_ticketmaster_url($pass_url);
        }else
            $result = fetch_events_from_ticketmaster($params);
        
        if ($result['_embedded']['events']) {
            $events = $result['_embedded']['events'];
        }

        if ($result['_links'] && $result['_links']['next'] && $result['_links']['next']['href']) {
            $next_page_url = $result['_links']['next']['href'];
             echo "{$country} -----> next page url is -> ". $next_page_url . "\n";
            $psw['next_page_url'] = $next_page_url;     
        }else{
            $psw['next_page_url'] = "";
        }

        if ($result['page']) {
            $current_page_number = $result['page']['number'];
            $psw['current_page_number'] = $current_page_number;
        }
       
        Configurations::set_value("ticketmaster_latlong.psw", json_encode($psw));
        print_debug("{$country} Events count is ", count($events), 1);
        if ($result['errors'][0]['status'] && $result['errors'][0]['status'] == 400) {
            $tca_slack_obj = array('message' =>  '400 : stopped', 'params' => json_encode($params), 'psw' => json_encode(array('page' => $psw['current_page_number'],'last_city_id' => $psw['last_city_id'])) );
            Functions::slack_push("Latlong Scrapper Stopped",'ticketmaster_scrapper','Ticketmaster Importer', $tca_slack_obj);
            die();
            exit(0);
        } 
        if($events) {
            foreach ($events as $obj) {
                sleep(2);
                // echo json_encode($obj);
                //print_r($obj);
                
                $event = decode_ticketmaster_event($obj, $affiliate);
                if ($event && is_array($event) && count($event) > 0) {
                    echo "\n---> {$event['event_id']}  -> decoded successfully";
                }else{
                    continue;
                }
                //print_r($event);
                //exit(0);
                // print_debug("Event", $event, 1);
                $event_id = $event['event_id'];

                $action = detect_action($event_id, $event);
                print_debug("Event action is ", $action, 1);
                
                if ($action == DB::INSERT) {
                 
                   
                    try {
                        $insertID = Event::insert_event_cron($event);
                        if($insertID > 0) {
                            
                            // store md5string memcache 
                            if(isset($event['md5_event_key']) && !empty($event['md5_event_key'])){
                                Functions::set_memcache($event['md5_event_key'], $event_id, 432000); 
                                //cache for 5 day  = 60*60 * 24 * 5 //432000
                                Functions::slack_push("Ticketmaster event Created",'ticket_master_md5','Ticketmaster Importer', array("event_id" => $event_id, "string" => $event['md5_event_key'], "ae_url" => "https://allevents.in/e/" . $event_id));
                            }

                            //extract cats,tags with our own algo also
                            try {
                                $extracted_entities = Event::identifyCategories($event['eventname']);
                                if($extracted_entities) {
                                    $categories = implode(",", $event['categories']);
                                    if($extracted_entities['keywords']['geometry'])
                                        unset($extracted_entities['keywords']['geometry']);
                                    if ($extracted_entities['keywords']['Geometry']){
                                        unset($extracted_entities['keywords']['Geometry']);
                                    }
                                    $tags = implode(",", $extracted_entities['keywords']);
                                    Event::update_event_ext_catags($event_id, $categories, $tags);
                                    print_debug("Extracted Entities", array($event_id, $categories, $tags), 1);
                                }else{
                                    Event::update_event_ext_catags($event_id, implode(",", $event['categories']), '');
                                    print_debug("Extracted Entities", array($event_id, implode(",", $event['categories']), ''), 1);
                                }
                            } catch (Exception $e) {
                            }

                            $aesqs->sendMessage(json_encode(array("event"=> $event, "action" => 'IMAGES')));
                            $epsqs->sendMessage(json_encode(array("event_id"=>$event_id, "published_by" => 0)));
                            print_debug('Inserted', $event_id, 1, "green"); 
                            Event::update_event_banner_cron($event);
                            Functions::slack_push("Ticketmaster event Created",'ticketmaster_ecreated','Ticketmaster Importer', array("event_id" => $event_id, "ticket_url" => $event['ticket_url'], "ae_url" => "https://allevents.in/e/" . $event_id));
                            //exit(0);
                        }  else print_debug('Could not Insert(' . $event['privacy'] . ')' , $event_id, 1, "red");  
                    } catch (Exception $e) {
                        echo $e->getMessage();
                    }
                }

                if ($action == DB::UPDATE) {
                  
                    $updatedID = Event::update_event_cron($event);
                    try {
                        if($updatedID > 0) {

                            // store md5string memcache 
                            if(isset($event['md5_event_key']) && !empty($event['md5_event_key'])){
                                Functions::set_memcache($event['md5_event_key'], $event_id, 60*60); 
                                //cache for an hour = 60*60 //259200
                                Functions::slack_push("Ticketmaster event Created",'ticket_master_md5','Ticketmaster Importer', array("event_id" => $event_id, "string" => $event['md5_event_key'], "ae_url" => "https://allevents.in/e/" . $event_id));
                            }

                            //extract cats,tags with our own algo also
                            $extracted_entities = Event::identifyCategories($event['eventname']);
                            if(is_array($extracted_entities) && count($extracted_entities) > 0) {
                                $categories = implode(",", $event['categories']);
                                if($extracted_entities['keywords']['geometry'])
                                    unset($extracted_entities['keywords']['geometry']);
                                if ($extracted_entities['keywords']['Geometry']){
                                    unset($extracted_entities['keywords']['Geometry']);
                                }
                                $tags = implode(",", $extracted_entities['keywords']);
                                Event::update_event_ext_catags($event_id, $categories, $tags);
                                print_debug("Extracted Entities", array($event_id, $categories, $tags), 1);
                            }else{
                                Event::update_event_ext_catags($event_id, implode(",", $event['categories']), '');
                                print_debug("Extracted Entities", array($event_id, implode(",", $event['categories']), ''), 1);
                            }

                            $aesqs->sendMessage(json_encode(array("event"=> $event, "action" => 'IMAGES')));
                            print_debug('Updated', $event_id . " -> " . $event['start_time'], 1);
                            Functions::slack_push("Ticketmaster event Updated",'ticketmaster_eupdated','Ticketmaster Importer', array("event_id" => $event_id, "ticket_url" => $event['ticket_url'], "ae_url" => "https://allevents.in/e/" . $event_id));
                        }
                    } catch (Exception $e) {
                        echo $e->getMessage();
                    }
                }

                try {
                    if($event['params'] && (count($event['params']) > 0)){
                        echo "\n -------> parmas for {$event_id}\n";
                        $event['params']['last_updated_from_source']  = time();
                        if (isset($event['origin_url']) && !empty($event['origin_url'])) {
                            $event['params']['ticket_url'] = $event['origin_url'];
                        }
                        print_r($event['params']);
                        update_ext_event_params($event_id, $event['params']);
                    }
                } catch (Exception $e) {
                    echo $e->getMessage();
                }

                //exit(0);
                /*if (is_array($event['performers']) && count($event['performers']) > 0) {
                    $performers = $event['performers'];
                    $performers_temp = array();
                    foreach ($performers as $performer) {
                        $performers_temp['performers'][] = $performer;
                    }
                    if ($performers_temp['performers']) {
                        print_r($performers_temp);
                        update_ext_event_params($event_id, $performers_temp);
                    }
                    print_debug('Updated performers', $event_id, 1);
                }
                
                /*try {
                    $result = fetch_event_deta_from_ticket_url($event);
                    if ($result['results']) {
                        if ($result['results']['all_json']) {
                            $event_schema_value = "";
                            if (array_key_exists("type_Event", $result['results']['all_json'])) {
                                $event_schema_value = $result['results']['all_json']['type_Event'];
                            }else{
                                $event_schema_array = array("BusinessEvent","ChildrensEvent","ComedyEvent","CourseInstance","DanceEvent","DeliveryEvent","EducationEvent","EventSeries","ExhibitionEvent","Festival","FoodEvent","LiteraryEvent","MusicEvent","PublicationEvent","SaleEvent","ScreeningEvent","SocialEvent","SportsEvent","TheaterEvent","VisualArtsEvent");
                                foreach ($result['results']['all_json'] as $key => $value) {
                                    if (in_array(substr($key,5), $event_schema_array)) {
                                        $event_schema_value = $result['results']['all_json'][$key];
                                    }
                                }
                            }
                            if ($event_schema_value) {
                               extend_ticket_obj($result['results']['end_url'],$event_schema_value, $event);
                            } else{
                                log_ticket_data($event, 'ticketmaster-crawled', "", $result['results']['end_url']);
                            }
                        } else {
                            log_ticket_data($event, 'ticketmaster-crawled', "", $result['results']['end_url']);
                        }
                    } else  {
                        print_debug('Skipped', "No result found", 1, "yellow");
                        log_ticket_data($event, 'crawled');
                    }
                } catch (Exception $e) {
                }*/

                sleep(5);
            }
        }
        //exit(0);
        if ($psw['next_page_url']) {
            get_events_from_ticketmaster($psw, $affiliate, $params);
        }else{
            echo "\n finising....next page is not present";
        }
    } catch (Exception $e) {
        
    }
}

function resolve_venue_details($obj_city, $event){
    $probable_cities = GEO::nearby_locations($event['venue']['latitude'],$event['venue']['longitude'],20);
    if (is_array($probable_cities) && count($probable_cities) > 0) {
        $city_match_score = array();

        foreach ($probable_cities as $key => $value) {
            $city_match_score[$key] = levenshtein($obj_city, $value["city"]);
        }

        array_multisort($city_match_score, SORT_ASC, $probable_cities);
        //print_r($probable_cities[0]);
        $event['venue']['city'] = $probable_cities[0]['city'];
        $event['venue']['state'] = $probable_cities[0]['region_code'];
        $event['venue']['country'] = $probable_cities[0]['country'];
        $event['venue']['address'] = $event['venue']['address'] . ", " . $event['venue']['city'] . ", " . $event['venue']['country'];
        return $event;
    }else 
        return false;
}

function decode_ticketmaster_event($obj, $affiliate) {
    global $cityNotFoundList;
    global $categories_mapping;
    global $params;
    $prefix = $affiliate['id'] * 1000;
    $event_id = $prefix . substr(number_format(time() * rand(1,getrandmax()),0,'',''), 0, 10);

    //check is past date event or not
    if (isset($obj['dates']['end']['dateTime']) && !empty($obj['dates']['end']['dateTime']) && (strtotime($obj['dates']['end']['dateTime']) < time()) ) {
        echo "end date is lesser than current -> not importing\n";
        return array();
    }else if(isset($obj['dates']['start']['dateTime']) && !empty($obj['dates']['start']['dateTime']) && (strtotime($obj['dates']['start']['dateTime']) < time())){
        echo "start date is lesser than current -> not importing\n";
        return array();
    }

    //find venue name from api call
    if (!$obj['_embedded']['venues'][0]['name'] && $obj['_links']['venues'][0]['href']){
        sleep(1);
        $venue_url =  $url = strtok($obj['_links']['venues'][0]['href'], '?');;
        $pass_url = "http://app.ticketmaster.com" . $venue_url . "?apikey=" . $params['apikey'];
        $result = fetch_events_from_ticketmaster_url($pass_url);
        if ($result && $result['name']) {
            $obj['_embedded']['venues'][0]['name'] = $result['name'];
        }
    }

    $md5_source_event_key = "";
    if ($obj['_embedded']['venues'][0]['name'] && $obj['_embedded']['venues'][0]['city']['name']) {
        $md5_source_event_key = hash('md5', $obj['_embedded']['venues'][0]['city']['name'] . $obj['_embedded']['venues'][0]['name'] . html_entity_decode($obj['name']));
    }

    $md5_source_id_exist = 0;
    print_r([$event_id]);

    $is_import_event = true;
    if ($md5_source_event_key) {
        //this will remove old logic entry to source event link with obj-id
        print_debug("\n Will remove event if original source id is there", "", 1, "blue"); 
        $tm_source_id_exist = get_event_status_from_source_id($affiliate['id'], $obj['id']);
        if ($tm_source_id_exist) {
            $is_spam = Event::mark_as_spam($tm_source_id_exist['event_id']);
            print_debug("Error", $tm_source_id_exist['event_id'] . " -> event mark as spammed -> {$is_spam} ", 1, "red_bg");
        }

        //check new md5 hash logic
        $md5_source_id_exist = get_event_status_from_source_id($affiliate['id'], $md5_source_event_key);

        print_r([$md5_source_id_exist, $md5_source_event_key, $obj['_embedded']['venues'][0]['city']['name'] , $obj['_embedded']['venues'][0]['name'] , html_entity_decode($obj['name'])]);
        if (!$md5_source_id_exist) {
            /*$old_source_event_exist = get_event_status_from_source_id($affiliate['id'], $obj['id']);
            if ($old_source_event_exist) {
                $event_id = $old_source_event_exist['event_id'];
                print_debug("\n Found record from DB", "-> Repacing existing event_id -> {$event_id}", 1, "green"); 
                print_r($old_source_event_exist);
            }*/

            print_r([$affiliate['id'], $md5_source_event_key, $event_id]);

            //for older replacement - not needed as ruchitbhai said
            //$inserte_id = replace_event_id_source_id($affiliate['id'], $md5_source_event_key, $event_id);

            //new entry
            $inserte_id = link_event_id_source_id($affiliate['id'], $md5_source_event_key, $event_id);
            print_debug("\n Linking Inserted/Replaced", "{$md5_event_key}-> linking {$event_id} ->  inserted id is -> " . $inserte_id, 1, "green"); 
        }else{
            print_debug("\n Will write code for slots", "", 1, "blue"); 

            $event_id = $event_id_from_source = $md5_source_id_exist['event_id'];
            $is_import_event = false;
            print_debug("\n MD5 Linking aleady exists", "{$event_id} -> {$md5_event_key}", 1, "red"); 

            //this will remove old logic entry to source event link with obj-id
            print_debug("\n Will remove event if original source id is there", "", 1, "blue"); 
            $tm_source_id_exist = get_event_status_from_source_id($affiliate['id'], $obj['id']);
            if ($tm_source_id_exist) {
                $is_spam = Event::mark_as_spam($tm_source_id_exist['event_id']);
                print_debug("Error", $tm_source_id_exist['event_id'] . " -> event mark as spammed -> {$is_spam} ", 1, "red_bg");
            }

            //write slots code here.

            $payload_slots = array();
            //$hour_time = substr($obj['dates']['start']['localTime'], 0, 5); //19:30:00
            if (isset($obj['dates']['start']['localTime']) && !empty($obj['dates']['start']['localTime'])) {
                $start_time = $obj['dates']['start']['localDate'] . " " . $obj['dates']['start']['localTime'];
                $start_time = new DateTime($start_time);
                $start_time = $start_time->format('Y-m-d H:i');
                $slot_type = "datetime"; 
            }else{
                //only for date because local time is not there
                $start_time = $obj['dates']['start']['localDate'];
                $start_time = new DateTime($start_time);
                $start_time = $start_time->format('Y-m-d');
                $slot_type = "date"; 
            }

            //ticekt url
            $ticket_url = urldecode($obj['url']); //affiliate ID
            $ticket_url = str_replace("http://", "https://", $ticket_url);

            array_push($payload_slots,array(
                "slot_value"=>$start_time,
                "slot_type"=> $slot_type,
                "ticket_url"=>$ticket_url
            ));

            $payload_for_adding_slots = [
                "slots" => $payload_slots,
                "event_id" => $event_id_from_source
            ];   

            $slots = Functions::addSlots($payload_for_adding_slots);
            print_r([$event_id_from_source, 'slots response count' => $slots]);
            print_debug("\n {$event_id_from_source} ->  slots count updated -> {$slots}", "", 1, "blue"); 
        }
    }else{
        print_debug("\n MD5 is not generated", "", 1, "blue"); 
        return array();
    }

    if (!$is_import_event) {
        print_debug("\n EVENT CREATION not needed - slot already added", "", 1, "red"); 
        return array();
    }

    $md5_event_key = html_entity_decode($obj['name']) . "_" . $obj['dates']['start']['localDate'];
    if ($obj['_embedded']['venues'][0]['name']) {
        $md5_event_key .= "_" . $obj['_embedded']['venues'][0]['name'];
    }

    $event = array('event_id' => $event_id);
    
    /*print_r($event);
    exit(0);*/

    $event['md5_event_key'] = $func_key;
    $event['eventname'] = html_entity_decode($obj['name']);
    $event['ticket_url'] = urldecode($obj['url']); //affiliate ID
    $event['ticket_url'] = str_replace("http://", "https://", $event['ticket_url']);
    
    if (isset($obj['dates']['end']['dateTime']) && !empty($obj['dates']['end']['dateTime']) && (strtotime($obj['dates']['end']['dateTime']) < time()) ) {
        echo "end date is lesser than current -> not importing\n";
        return array();
    }else if(isset($obj['dates']['start']['dateTime']) && !empty($obj['dates']['start']['dateTime']) && (strtotime($obj['dates']['start']['dateTime']) < time())){
        echo "start date is lesser than current -> not importing\n";
        return array();
    }

    $event['start_time'] = $obj['dates']['start']['localDate'] . "T" . $obj['dates']['start']['localTime'];
    //$event['start_time'] = substr($obj['dates']['start']['dateTime'], 0, strpos($obj['dates']['start']['dateTime'], "Z"));
    if (isset($obj['dates']['end']) && !empty($obj['dates']['end'])) {
        $event['end_time'] = $obj['dates']['end']['localDate'] . "T" . $obj['dates']['end']['localTime'];
    }else{
        $end_imestamp = strtotime($event['start_time']) + 60 * 60 * 2;
        $event['end_time'] = substr(date('c', $end_imestamp), 0, -6);
    }

    
    if ($obj['_embedded']['venues'][0]) {
        $event['venue'] = array();
        if ($obj['_embedded']['venues'][0]['name']) {
            $event['location'] = $obj['_embedded']['venues'][0]['name'];
        }
        $event['venue']['address'] = ($obj['_embedded']['venues'][0]['address']['line1']? $obj['_embedded']['venues'][0]['address']['line1'] . ", " : "") . $obj['_embedded']['venues'][0]['name'];
        $event['venue']['city'] = $obj['_embedded']['venues'][0]['city']['name'];
        $event['venue']['state'] = $obj['_embedded']['venues'][0]['state']['stateCode'];
        $event['venue']['country'] = $obj['_embedded']['venues'][0]['country']['countryCode'];
        $event['venue']['longitude'] = $obj['_embedded']['venues'][0]['location']['longitude'];
        $event['venue']['latitude'] = $obj['_embedded']['venues'][0]['location']['latitude'];
    }

    if(isset($event['venue']['country']) && strlen($event['venue']['country']) == 2) {
        $country = get_country($event['venue']['country']);
        if($country) $event['venue']['country'] = $country;
    }

    if($event['venue']['latitude'] && $event['venue']['longitude']){
        if ($event['venue']['city'] && $event['venue']['state'] && $event['venue']['country']) {
            $is_city_exist = is_city_exist($event['venue']['city'], $event['venue']['state'], $event['venue']['country']);

            if ($is_city_exist) {
                echo "\n ************* city is exist ******* \n";
            }else{
                echo "\n ************* city not exist ******* \n";
                $event = resolve_venue_details($obj['_embedded']['venues'][0]['city']['name'], $event);
            }
        }else{
            $event = resolve_venue_details($obj['_embedded']['venues'][0]['city']['name'], $event);
        }

        if ($event && $event['venue']['city'] && $event['venue']['state'] && $event['venue']['country']) {
            echo "\n ************* Event venue Validated sucessfully ******* \n";
        }else{
            $temp = array('ticketmaster_event_id' => $obj['id'],'city' => $event['venue']['city'],'state' => $event['venue']['state'],'country' => $event['venue']['country']);
            fwrite($cityNotFoundList, json_encode($temp) . ",". PHP_EOL);
            return array();
        }
    }else{
        $temp = array('ticketmaster_event_id' => $obj['id'],'city' => $event['venue']['city'],'state' => $event['venue']['state'],'country' => $event['venue']['country']);
            fwrite($cityNotFoundList, json_encode($temp) . ",". PHP_EOL);
        return array();
    }
    
    $timezone = Geo::get_timezone($event['venue']['city'], $event['venue']['state'], $event['venue']['country']);
    $event['timezone'] = $timezone;
    if (is_array($obj['images']) && count($obj['images']) > 0) {
        foreach ($obj['images'] as $image) {
            if ($image['ratio']== "16_9" && $image['width'] == 1024) {
                $event['banner_url'] = $image['url'];
            }

            if ($image['ratio']== "3_2" && $image['width'] == 640) {
                $thumb_url = download_image($image['url'],array('w' => 400, 'h' => 400));
                if($thumb_url){ 
                    $image['url'] = $thumb_url;
                    print_debug("Thumb URL", $image['url'], 1);
                    $event['thumb_url'] = $image['url'];
                }else if ($event['banner_url']) {
                    $thumb_url = download_image($event['banner_url'],array('w' => 400, 'h' => 400));
                    if($thumb_url){
                        $event['thumb_url'] = $thumb_url;
                        print_debug("Thumb URL",$event['thumb_url'], 1);                    
                    }
                }else{
                    $event['thumb_url'] = $image['url'];
                }
                
            }
        }
    }

    $event['is_date_only'] = false;
    $event['privacy'] = "open";
    $event['affiliate_id'] = $affiliate['id'];
    $event['updated_time'] = date(DATE_ATOM);
    
    if ($obj['priceRanges']) {
        /*
        [ticket_currency] => 
            [ticket_url] => https://www.eventbrite.com/e/theater-talks-a-soldiers-play-tickets-86320859013
            [ticket_domain] => eventbrite.com
            [ticket_url_last_fetched] => 1577258265
            [min_ticket_price] => 0
            [max_ticket_price] => 0
            [ticket_platform] => eventbrite
        */
        $event['params']['ticket_domain'] = $event['url'];
        $event['params']['ticket_domain'] = "ticketmaster.com";
        $event['params']['ticket_platform'] = "ticketmaster";
        $event['params']['min_ticket_price'] = number_format($obj['priceRanges'][0]['min'],2,'.','');
        $event['params']['max_ticket_price'] = number_format($obj['priceRanges'][0]['max'],2,'.','');
        $event['params']['ticket_currency'] = $obj['priceRanges'][0]['currency'];
        $event['params']['tickets'][] = array('name' => ucfirst($obj['priceRanges'][0]['type']), 'price' => $event['params']['min_ticket_price'], 'availability' => "https://schema.org/InStock", 'priceCurrency' => $event['params']['ticket_currency']);
        $event['params']['tickets'][] = array('name' => ucfirst($obj['priceRanges'][0]['type']), 'price' => $event['params']['max_ticket_price'], 'availability' => "https://schema.org/InStock", 'priceCurrency' => $event['params']['ticket_currency']);

    }

    if (is_array($obj['classifications']) && count($obj['classifications']) > 0) {
        foreach ($obj['classifications'] as $e_category) {
            $temp_category = strtolower($e_category['segment']['name']);
            //print_r(array($temp_category, $categories_mapping));
            if (array_key_exists($temp_category, $categories_mapping)){
                if(!in_array($categories_mapping[$temp_category], $event['categories'])) $event['categories'][] = $categories_mapping[$temp_category];
                //echo "** ctegory exist {$temp_category} \n";
            }else{
                //echo "** ctegory not exist {$temp_category} \n";
                if (strpos($temp_category, ' & ') !== false) {
                    $temp_category = explode(",", str_replace(" & ", ",", $temp_category));
                    if (is_array($temp_category) && count($temp_category) > 0) {
                        foreach ($temp_category as $tmpcate) {
                           if(!in_array($tmpcate, $event['categories'])) $event['categories'][] = $tmpcate;
                        }
                    }
                }else{
                     if(!in_array($temp_category, $event['categories'])) $event['categories'][] = $temp_category;
                }
            }
        }
    }

    try {
        //make description better
        if ($obj['pleaseNote']) {
            $event['description'] = $event['description'] ."<br><b>Please Note: </b><br>" . $obj['pleaseNote'] . "<br/><br/>";
        }

        if ($obj['info']) {
            $event['description'] = $event['description'] ."<br><b>Event Information:</b><br>" . $obj['info'] . "<br/><br/>";
        }

        $poisen_keywords = array("Team", "Country");

        if (is_array($obj['_embedded']['attractions']) && count($obj['_embedded']['attractions']) > 0) {
            $event['description'] = $event['description'] . "\n<b>Popular in " . $event['venue']['city'] .  "</b><ul>";
            foreach ($obj['_embedded']['attractions'] as $attraction) {
                $attraction_description = "<li>" . $attraction['name'] ;
                if (is_array($attraction['classifications']) && count($attraction['classifications']) > 0) {
                    $attraction_categories = array();
                    if (count($obj['_embedded']['attractions']) < 4) {
                        $event['params']['performers'][] = array('@type' =>  'Organization', 'name' => $attraction['name']);
                    }else{
                        $event['params']['performers'][] = array('@type' =>  'Person', 'name' => $attraction['name']);
                    }
                    foreach ($attraction['classifications'] as  $clf) {
                        if ($clf['segment']['name']) {
                            if(strtolower($clf['segment']['name']) != "country")
                                $attraction_categories[] = $clf['segment']['name'];
                        }
                        if ($clf['genre']['name'] && strtolower($clf['genre']['name']) !="undefined") {
                            if(strtolower($clf['genre']['name']) != "country"){
                                if(!in_array($clf['genre']['name'], $attraction_categories)){
                                    $attraction_categories[] = $clf['genre']['name'];
                                }
                            }
                        }
                        if ($clf['subGenre']['name'] && strtolower($clf['subGenre']['name']) != "undefined") {
                            if(strtolower($clf['subGenre']['name']) != "country"){
                                if(!in_array($clf['genre']['name'], $attraction_categories)){
                                    $attraction_categories[] = $clf['subGenre']['name'];
                                }
                            }
                        }
                    }
                    $attraction_description = $attraction_description . " which is specially known for ". implode(", ", $attraction_categories) . ".";
                }
                /*if ($attraction['upcomingEvents']) {
                    $attraction_description = $attraction_description . " has ". $attraction['upcomingEvents']['_total'] . " upcoming events."; 
                }*/
                $event['description'] = $event['description']  . $attraction_description . "</li>";
            }
            $event['description'] = $event['description']  . "</ul><br/>";
        }

        if ($obj['ticketLimit']['info']) {
            $event['description'] = $event['description'] ."<b>Ticket Limit:</b><br>" . $obj['ticketLimit']['info'] . " Prices are subject to change." . "<br/><br/>";
        }
        
        if ($obj['accessibility']['info']) {
            $event['description'] = $event['description'] ."<b>Accessibility:</b><br>" . $obj['accessibility']['info'] . "<br/><br/>";
        }

        if ($event['venue']['address'] != "") {
            $event['description'] = $event['description'] ."<b>Venue Details:</b><br>";
            if (trim($event['location'])) {
                $event['description'] = $event['description'] . $event['location'] . ",<br/>" . $event['venue']['address'] . ",<br/>" . $event['venue']['city']. ", " .  $event['venue']['country']. "<br/><br/>";
            }else{
                $event['description'] = $event['description'] . $event['venue']['address'] . ",<br/>" . $event['venue']['city']. ", " .  $event['venue']['country']. "<br/><br/>";
            }             
        }

        if ($obj['seatmap']['staticUrl']) {
            $event['description'] = $event['description'] ."<b>Seatmap:</b><br>" . $obj['seatmap']['staticUrl'] . "<br/><br/>";
            //$event['params']['seatmap_url'] = $obj['seatmap']['staticUrl'];
        }
    } catch (Exception $e) {
        return "";
    }

    //print_r($event);
    // print_r($event['venue']);
    //exit(0);
    /*print_r($event);
    exit(0);*/
    /*$sign = substr($obj['startdate'], -6, 1);
    $timezone = ($sign == '-' || $sign == '+') ?
            substr($obj['startdate'], -6, 3) . ":" . substr($obj['startdate'], -2, 2) : 0;*/
    
    /*$probable_cities = GEO::nearby_locations($obj['venue']['latitude'],$obj['venue']['longitude'],20);

    $city_match_score = array();

    foreach ($probable_cities as $key => $value) {
        $city_match_score[$key] = levenshtein($obj['venue']['town'], $value["city"]);
    }

    array_multisort($city_match_score, SORT_ASC, $probable_cities);
    $event = array('event_id' => $event_id,
       
        'start_time' => substr($obj['startdate'], 0, 19),
        'timezone' => isset($probable_cities[0]["timezone"]) ? $probable_cities[0]["timezone"] : $timezone,
        'end_time' => substr($obj['enddate'], 0, 19),
        'description' => $obj['description'],
    );*/
    
    /*$event['venue'] = Geo::resolve_venue($event['location'], $event['venue']);

    if(isset($obj['organizer']['facebook']) && $obj['organizer']['facebook']) {
        $db_org = find_organizer_page($obj['organizer']['facebook']);
        if($db_org) {
            $event['owner'] = array('name'=> $db_org['name'], 'id'=> $db_org['facebook_id']);
        } else {
            print_debug("Error", "Could not find organizer page for {$obj['organizer']['facebook']}", 1, "red_bg");
        }
    }

    if ($obj['artists']) {
        echo "event_id -> {$event['event_id']} \n";
        $event['performers'] = $obj['artists'];
    }
    if(isset($obj['organizer']['facebook']) && $obj['organizer']['facebook']) {
        $db_org = find_organizer_page($obj['organizer']['facebook']);
        if($db_org) {
            $event['owner'] = array('name'=> $db_org['name'], 'id'=> $db_org['facebook_id']);
        } else {
            print_debug("Error", "Could not find organizer page for {$obj['organizer']['facebook']}", 1, "red_bg");
        }
    }
    */
   
    return $event;
}

function decode_ticketmaster_event_old($obj, $affiliate) {
    global $cityNotFoundList;
    global $categories_mapping;
    $prefix = $affiliate['id'] * 1000;

    $md5_event_key = html_entity_decode($obj['name']) . "_" . $obj['dates']['start']['localDate'];
    if ($obj['_embedded']['venues'][0]['name']) {
        $md5_event_key .= "_" . $obj['_embedded']['venues'][0]['name'];
    }

    $func_key = "TicketMaster_decode_event_" . md5($md5_event_key);
    $result = Functions::get_memcache($func_key);
    if($result){
        print_debug("\nEvent Key Present Time", "{$obj['id']} - { $func_key }", 1, "red"); 
        Functions::slack_push("Skipping Decode - Event Key Present Time ",'ticket_master_md5','Ticketmaster Importer', array("t_event_id" => $obj['id'], "md5_key" => $func_key, "ticket master url" => $obj['url'], "memcache result" => $result));
        Functions::slack_push("Skipping Decode - Event Key Present Time ",'ticket_master_md5_skipping','Ticketmaster Importer', array("t_event_id" => $obj['id'], "md5_key" => $func_key, "ticket master url" => $obj['url'], "memcache result" => $result));
        return array();
    }else{
        //Functions::set_memcache($func_key,$obj['id'], 432000); 
        print_debug("\nEvent Key Not Present", "{$obj['id']} - { $func_key }", 1, "green"); 
        Functions::slack_push("Decoding it - Event Key Not Present ",'ticket_master_md5','Ticketmaster Importer', array("t_event_id" => $obj['id'], "md5_key" => $func_key, "ticket master url" => $obj['url']));
    }
    //return array();
    //Functions::set_memcache($func_key, $obj['id'], 3600); //cache for an hour = 60*60

    // echo "<pre>";
    // print_r(array($md5_event_key,$func_key, $result));
    // exit(0);

    $event_id = $prefix . substr(number_format(time() * rand(1,getrandmax()),0,'',''), 0, 10);
    $event_exist_data = get_event_status_from_source_id($affiliate['id'], $obj['id']);
    /* echo "<pre>";
    print_r($func_key);
    exit(0);*/
    if ($event_exist_data) {
        //print_r($event_exist_data);
        $event_id = $event_exist_data['event_id'];
        print_debug("\nLinking Present", "{$obj['id']} -> {$event_id}", 1, "red"); 

        $is_update_event = detect_action_existing($event_id);
        if (!$is_update_event) {
            return array();
        }
        
        //return array();
    }else{
        $inserte_id = link_event_id_source_id($affiliate['id'], $obj['id'], $event_id);
        print_debug("\n Linking Inserted", "{$obj['id']}-> linking {$event_id} ->  inserted id is -> " . $inserte_id, 1, "green"); 
    }   
    
    $event = array('event_id' => $event_id);
    
    /*print_r($event);
    exit(0);*/

    $event['md5_event_key'] = $func_key;
    $event['eventname'] = html_entity_decode($obj['name']);
    $event['ticket_url'] = urldecode($obj['url']); //affiliate ID
    $event['ticket_url'] = str_replace("http://", "https://", $event['ticket_url']);
    
    if (isset($obj['dates']['end']['dateTime']) && !empty($obj['dates']['end']['dateTime']) && (strtotime($obj['dates']['end']['dateTime']) < time()) ) {
        echo "end date is lesser than current -> not importing\n";
        return array();
    }else if(isset($obj['dates']['start']['dateTime']) && !empty($obj['dates']['start']['dateTime']) && (strtotime($obj['dates']['start']['dateTime']) < time())){
        echo "start date is lesser than current -> not importing\n";
        return array();
    }

    $event['start_time'] = $obj['dates']['start']['localDate'] . "T" . $obj['dates']['start']['localTime'];
    //$event['start_time'] = substr($obj['dates']['start']['dateTime'], 0, strpos($obj['dates']['start']['dateTime'], "Z"));
    if (isset($obj['dates']['end']) && !empty($obj['dates']['end'])) {
        $event['end_time'] = $obj['dates']['end']['localDate'] . "T" . $obj['dates']['end']['localTime'];
    }else{
        $end_imestamp = strtotime($event['start_time']) + 60 * 60 * 2;
        $event['end_time'] = substr(date('c', $end_imestamp), 0, -6);
    }

    
    if ($obj['_embedded']['venues'][0]) {
        $event['venue'] = array();
        if ($obj['_embedded']['venues'][0]['name']) {
            $event['location'] = $obj['_embedded']['venues'][0]['name'];
        }
        $event['venue']['address'] = ($obj['_embedded']['venues'][0]['address']['line1']? $obj['_embedded']['venues'][0]['address']['line1'] . ", " : "") . $obj['_embedded']['venues'][0]['name'];
        $event['venue']['city'] = $obj['_embedded']['venues'][0]['city']['name'];
        $event['venue']['state'] = $obj['_embedded']['venues'][0]['state']['stateCode'];
        $event['venue']['country'] = $obj['_embedded']['venues'][0]['country']['countryCode'];
        $event['venue']['longitude'] = $obj['_embedded']['venues'][0]['location']['longitude'];
        $event['venue']['latitude'] = $obj['_embedded']['venues'][0]['location']['latitude'];
    }

    if(isset($event['venue']['country']) && strlen($event['venue']['country']) == 2) {
        $country = get_country($event['venue']['country']);
        if($country) $event['venue']['country'] = $country;
    }

    if($event['venue']['latitude'] && $event['venue']['longitude']){
        if ($event['venue']['city'] && $event['venue']['state'] && $event['venue']['country']) {
            $is_city_exist = is_city_exist($event['venue']['city'], $event['venue']['state'], $event['venue']['country']);

            if ($is_city_exist) {
                echo "\n ************* city is exist ******* \n";
            }else{
                echo "\n ************* city not exist ******* \n";
                $event = resolve_venue_details($obj['_embedded']['venues'][0]['city']['name'], $event);
            }
        }else{
            $event = resolve_venue_details($obj['_embedded']['venues'][0]['city']['name'], $event);
        }

        if ($event && $event['venue']['city'] && $event['venue']['state'] && $event['venue']['country']) {
            echo "\n ************* Event venue Validated sucessfully ******* \n";
        }else{
            $temp = array('ticketmaster_event_id' => $obj['id'],'city' => $event['venue']['city'],'state' => $event['venue']['state'],'country' => $event['venue']['country']);
            fwrite($cityNotFoundList, json_encode($temp) . ",". PHP_EOL);
            return array();
        }
    }else{
        $temp = array('ticketmaster_event_id' => $obj['id'],'city' => $event['venue']['city'],'state' => $event['venue']['state'],'country' => $event['venue']['country']);
            fwrite($cityNotFoundList, json_encode($temp) . ",". PHP_EOL);
        return array();
    }
    
    $timezone = Geo::get_timezone($event['venue']['city'], $event['venue']['state'], $event['venue']['country']);
    $event['timezone'] = $timezone;
    if (is_array($obj['images']) && count($obj['images']) > 0) {
        foreach ($obj['images'] as $image) {
            if ($image['ratio']== "16_9" && $image['width'] == 1024) {
                $event['banner_url'] = $image['url'];
            }

            if ($image['ratio']== "3_2" && $image['width'] == 640) {
                $thumb_url = download_image($image['url'],array('w' => 400, 'h' => 400));
                if($thumb_url){ 
                    $image['url'] = $thumb_url;
                    print_debug("Thumb URL", $image['url'], 1);
                    $event['thumb_url'] = $image['url'];
                }else if ($event['banner_url']) {
                    $thumb_url = download_image($event['banner_url'],array('w' => 400, 'h' => 400));
                    if($thumb_url){
                        $event['thumb_url'] = $thumb_url;
                        print_debug("Thumb URL",$event['thumb_url'], 1);                    
                    }
                }else{
                    $event['thumb_url'] = $image['url'];
                }
                
            }
        }
    }

    $event['is_date_only'] = false;
    $event['privacy'] = "open";
    $event['affiliate_id'] = $affiliate['id'];
    $event['updated_time'] = date(DATE_ATOM);
    
    if ($obj['priceRanges']) {
        /*
        [ticket_currency] => 
            [ticket_url] => https://www.eventbrite.com/e/theater-talks-a-soldiers-play-tickets-86320859013
            [ticket_domain] => eventbrite.com
            [ticket_url_last_fetched] => 1577258265
            [min_ticket_price] => 0
            [max_ticket_price] => 0
            [ticket_platform] => eventbrite
        */
        $event['params']['ticket_domain'] = $event['url'];
        $event['params']['ticket_domain'] = "ticketmaster.com";
        $event['params']['ticket_platform'] = "ticketmaster";
        $event['params']['min_ticket_price'] = number_format($obj['priceRanges'][0]['min'],2,'.','');
        $event['params']['max_ticket_price'] = number_format($obj['priceRanges'][0]['max'],2,'.','');
        $event['params']['ticket_currency'] = $obj['priceRanges'][0]['currency'];
        $event['params']['tickets'][] = array('name' => ucfirst($obj['priceRanges'][0]['type']), 'price' => $event['params']['min_ticket_price'], 'availability' => "https://schema.org/InStock", 'priceCurrency' => $event['params']['ticket_currency']);
        $event['params']['tickets'][] = array('name' => ucfirst($obj['priceRanges'][0]['type']), 'price' => $event['params']['max_ticket_price'], 'availability' => "https://schema.org/InStock", 'priceCurrency' => $event['params']['ticket_currency']);

    }

    if (is_array($obj['classifications']) && count($obj['classifications']) > 0) {
        foreach ($obj['classifications'] as $e_category) {
            $temp_category = strtolower($e_category['segment']['name']);
            //print_r(array($temp_category, $categories_mapping));
            if (array_key_exists($temp_category, $categories_mapping)){
                if(!in_array($categories_mapping[$temp_category], $event['categories'])) $event['categories'][] = $categories_mapping[$temp_category];
                //echo "** ctegory exist {$temp_category} \n";
            }else{
                //echo "** ctegory not exist {$temp_category} \n";
                if (strpos($temp_category, ' & ') !== false) {
                    $temp_category = explode(",", str_replace(" & ", ",", $temp_category));
                    if (is_array($temp_category) && count($temp_category) > 0) {
                        foreach ($temp_category as $tmpcate) {
                           if(!in_array($tmpcate, $event['categories'])) $event['categories'][] = $tmpcate;
                        }
                    }
                }else{
                     if(!in_array($temp_category, $event['categories'])) $event['categories'][] = $temp_category;
                }
            }
        }
    }

    try {
        //make description better
        if ($obj['pleaseNote']) {
            $event['description'] = $event['description'] ."<br><b>Please Note: </b><br>" . $obj['pleaseNote'] . "<br/><br/>";
        }

        if ($obj['info']) {
            $event['description'] = $event['description'] ."<br><b>Event Information:</b><br>" . $obj['info'] . "<br/><br/>";
        }

        $poisen_keywords = array("Team", "Country");

        if (is_array($obj['_embedded']['attractions']) && count($obj['_embedded']['attractions']) > 0) {
            $event['description'] = $event['description'] . "\n<b>Popular in " . $event['venue']['city'] .  "</b><ul>";
            foreach ($obj['_embedded']['attractions'] as $attraction) {
                $attraction_description = "<li>" . $attraction['name'] ;
                if (is_array($attraction['classifications']) && count($attraction['classifications']) > 0) {
                    $attraction_categories = array();
                    if (count($obj['_embedded']['attractions']) < 4) {
                        $event['params']['performers'][] = array('@type' =>  'Organization', 'name' => $attraction['name']);
                    }else{
                        $event['params']['performers'][] = array('@type' =>  'Person', 'name' => $attraction['name']);
                    }
                    foreach ($attraction['classifications'] as  $clf) {
                        if ($clf['segment']['name']) {
                            if(strtolower($clf['segment']['name']) != "country")
                                $attraction_categories[] = $clf['segment']['name'];
                        }
                        if ($clf['genre']['name'] && strtolower($clf['genre']['name']) !="undefined") {
                            if(strtolower($clf['genre']['name']) != "country"){
                                if(!in_array($clf['genre']['name'], $attraction_categories)){
                                    $attraction_categories[] = $clf['genre']['name'];
                                }
                            }
                        }
                        if ($clf['subGenre']['name'] && strtolower($clf['subGenre']['name']) != "undefined") {
                            if(strtolower($clf['subGenre']['name']) != "country"){
                                if(!in_array($clf['genre']['name'], $attraction_categories)){
                                    $attraction_categories[] = $clf['subGenre']['name'];
                                }
                            }
                        }
                    }
                    $attraction_description = $attraction_description . " which is specially known for ". implode(", ", $attraction_categories) . ".";
                }
                /*if ($attraction['upcomingEvents']) {
                    $attraction_description = $attraction_description . " has ". $attraction['upcomingEvents']['_total'] . " upcoming events."; 
                }*/
                $event['description'] = $event['description']  . $attraction_description . "</li>";
            }
            $event['description'] = $event['description']  . "</ul><br/>";
        }

        if ($obj['ticketLimit']['info']) {
            $event['description'] = $event['description'] ."<b>Ticket Limit:</b><br>" . $obj['ticketLimit']['info'] . " Prices are subject to change." . "<br/><br/>";
        }
        
        if ($obj['accessibility']['info']) {
            $event['description'] = $event['description'] ."<b>Accessibility:</b><br>" . $obj['accessibility']['info'] . "<br/><br/>";
        }

        if ($event['venue']['address'] != "") {
            $event['description'] = $event['description'] ."<b>Venue Details:</b><br>";
            if (trim($event['location'])) {
                $event['description'] = $event['description'] . $event['location'] . ",<br/>" . $event['venue']['address'] . ",<br/>" . $event['venue']['city']. ", " .  $event['venue']['country']. "<br/><br/>";
            }else{
                $event['description'] = $event['description'] . $event['venue']['address'] . ",<br/>" . $event['venue']['city']. ", " .  $event['venue']['country']. "<br/><br/>";
            }             
        }

        if ($obj['seatmap']['staticUrl']) {
            $event['description'] = $event['description'] ."<b>Seatmap:</b><br>" . $obj['seatmap']['staticUrl'] . "<br/><br/>";
            //$event['params']['seatmap_url'] = $obj['seatmap']['staticUrl'];
        }
    } catch (Exception $e) {
        return "";
    }

    //print_r($event);
    // print_r($event['venue']);
    //exit(0);
    /*print_r($event);
    exit(0);*/
    /*$sign = substr($obj['startdate'], -6, 1);
    $timezone = ($sign == '-' || $sign == '+') ?
            substr($obj['startdate'], -6, 3) . ":" . substr($obj['startdate'], -2, 2) : 0;*/
    
    /*$probable_cities = GEO::nearby_locations($obj['venue']['latitude'],$obj['venue']['longitude'],20);

    $city_match_score = array();

    foreach ($probable_cities as $key => $value) {
        $city_match_score[$key] = levenshtein($obj['venue']['town'], $value["city"]);
    }

    array_multisort($city_match_score, SORT_ASC, $probable_cities);
    $event = array('event_id' => $event_id,
       
        'start_time' => substr($obj['startdate'], 0, 19),
        'timezone' => isset($probable_cities[0]["timezone"]) ? $probable_cities[0]["timezone"] : $timezone,
        'end_time' => substr($obj['enddate'], 0, 19),
        'description' => $obj['description'],
    );*/
    
    /*$event['venue'] = Geo::resolve_venue($event['location'], $event['venue']);

    if(isset($obj['organizer']['facebook']) && $obj['organizer']['facebook']) {
        $db_org = find_organizer_page($obj['organizer']['facebook']);
        if($db_org) {
            $event['owner'] = array('name'=> $db_org['name'], 'id'=> $db_org['facebook_id']);
        } else {
            print_debug("Error", "Could not find organizer page for {$obj['organizer']['facebook']}", 1, "red_bg");
        }
    }

    if ($obj['artists']) {
        echo "event_id -> {$event['event_id']} \n";
        $event['performers'] = $obj['artists'];
    }
    if(isset($obj['organizer']['facebook']) && $obj['organizer']['facebook']) {
        $db_org = find_organizer_page($obj['organizer']['facebook']);
        if($db_org) {
            $event['owner'] = array('name'=> $db_org['name'], 'id'=> $db_org['facebook_id']);
        } else {
            print_debug("Error", "Could not find organizer page for {$obj['organizer']['facebook']}", 1, "red_bg");
        }
    }
    */
   
    return $event;
}

function download_image($img_url,$conf = array()) {
     echo "Upload -->".$img_url."\n";
 
    //return download_image_node($img_url);
    $conf['image'] = $img_url;
    $data_string = array();
    foreach ($conf as $key => $value) {
        $data_string[] = $key . "=" . urlencode($value);
    }
    $data_string = implode("&", $data_string);

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, 'http://142.44.137.116:3233/?'.$data_string);
    if(time()%3==0){
        curl_setopt($ch, CURLOPT_URL,"http://104.236.16.255:3233/?".$data_string);
    }
    
    //gcp cloud function
    //curl_setopt($ch, CURLOPT_URL,"https://us-east1-image-upload-224812.cloudfunctions.net/function-1/?".$data_string);
  
    //aws docker swarm faas 
    curl_setopt($ch, CURLOPT_URL,"http://faas-az.allevents.in:3233/?".$data_string);

    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch); 
    curl_close($ch);
    $data = json_decode($response,true);
    if($data) {
        if(isset($data['cdn']))
            return $data['cdn'];
    }
    return false;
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

function extend_ticket_obj($ticket_url, $obj, $event){
    $ticket_url = strtok($ticket_url,'?');
    $ticket_domain = getDomain($ticket_url);
    $event_id = $event['event_id'];

    $ticket_obj = ($obj['offers']['offers'])? $obj['offers']['offers'] : $obj['offers'];

    if(!$ticket_obj) {
        log_ticket_data($event, 'ticketmaster-crawled', "", $ticket_url);
        return false;
    } 

    $ticket_price = array();
    $is_aggregate = false;

    // for ticket details
    $ticket_price['tickets'] = array();

    if (empty($ticket_obj[0])) {
        log_ticket_data($event, 'crawled');
        return false;
    }

    $i=0;
    foreach ($ticket_obj as $t) {
        if ($t['@type'] == "AggregateOffer") {
            $ticket_price['min_ticket_price'] = $t['lowPrice'];
            $ticket_price['max_ticket_price'] = $t['highPrice'];
            $ticket_price['ticket_currency'] = $t['priceCurrency'];
            $is_aggregate = true;
            continue;
        }
        if($t['name'] != "") $ticket_price['tickets'][$i]['name'] = $t['name'];
        if($t['availability'] != "")$ticket_price['tickets'][$i]['availability'] = (strpos($t['availability'], "schema.org")) ? $t['availability'] : ("https://schema.org/" . $t['availability']);
        if(isset($t['price']))$ticket_price['tickets'][$i]['price'] = $t['price'];
        
        $t['priceCurrency'] = ($t['priceCurrency'] != "") ? $t['priceCurrency'] : (($t['pricecurrency'] != "") ? $t['pricecurrency'] : "");
        if($t['priceCurrency'] != "") $ticket_price['tickets'][$i]['priceCurrency'] = $t['priceCurrency'];
        if($t['validFrom'] != ""){
            $ticket_price['tickets'][$i]['validFrom'] = $t['validFrom'];
            $ticket_price['tickets'][$i]['availabilityStarts'] = ($t['availabilityStarts'] != "") ?  $t['availabilityStarts']:$t['validFrom'];
        }
        if($t['availabilityEnds'] != "") $ticket_price['tickets'][$i]['availabilityEnds'] = $t['availabilityEnds'];
        $i++;
    }

    // Fetch performers
    if (isset($obj['performers']) || isset($obj['performer'])) {
        
        $performers = (isset($obj['performers'])) ? $obj['performers'] : $obj['performer'];
        foreach ($performers as $performer) {
            if (strtolower($performer['@type']) !== "organization") {
                if(array_key_exists('url', $performer)) unset($performer['url']);
                array_push($ticket_price['performers'], $performer);
            }
        }

        if (empty($ticket_price['performers']) || !$ticket_price['performers']) unset($ticket_price['performers']);
    }

    if(!$ticket_price['tickets']) unset($ticket_price['tickets']);

    // additional ticket details like platforms
    if(!$is_aggregate && $ticket_price['tickets']){
        $ticket_price_obj = array_map(function($details) {
          return $details['price'];
        }, $ticket_price['tickets']);

        $ticket_currency_obj = array_map(function($details) {
          return $details['priceCurrency'];
        }, $ticket_price['tickets']);

        $ticket_price['min_ticket_price'] = min($ticket_price_obj);
        $ticket_price['max_ticket_price'] = max($ticket_price_obj);
    }

    if ($ticket_price['ticket_currency'] == "" && $ticket_currency_obj[0]){
        $ticket_price['ticket_currency'] = $ticket_currency_obj[0] != "" ? $ticket_currency_obj[0] : "";
    }
    $ticket_price['ticket_url'] = $ticket_url;
    $ticket_price['ticket_domain'] = $ticket_domain;
    $ticket_price['ticket_url_last_fetched'] = time();
    $ticket_price['ticket_platform'] = $ticket_domain;
    $ticket_price['last_ticket_url'] = $ticket_url;
        
    if($ticket_price != null && (count($ticket_price) > 0)){
        $ticket_price['last_updated_from_source']  = time();
        update_ext_event_params($event_id, $ticket_price);
        log_ticket_data($event, 'schema_found_ticketmaster', json_encode($ticket_price['tickets']), $ticket_url);
        Functions::slack_push($event_id,'ticketmaster_scrapper','Ticketmaster Update', array("event_id" => $event_id, "ticket_url" => $ticket_url, "ae_url" => "https://allevents.in/e/" . $event_id));
    }else{
        $ticket_price = array( 'last_updated_from_source' => time());
        update_ext_event_params($event_id, $ticket_price);
    }
}

function update_ext_event_params($event_id, $obj) {
    //sleep(2);
    echo "update params starting {$event_id} -> ";
    print_r($obj);
    try {
        $db = new DB();
        $sql = "select ex_params from ext_events where event_id =:event_id limit 1";
        $db->query($sql, array("event_id" => $event_id));
        $event = $db->fetchAssoc();
        if($event) {
            $params = $event['ex_params'];
            if($params == ''){
                echo "update params blank {$event_id} -> ";
                $params = $obj;    
            }else {
                 echo "update params not blank {$event_id} -> ";
                $params = json_decode($params, true);
                foreach ($obj as $key => $value) {
                    $params[$key] = $value;
                }
            }
            echo "update params final {$event_id} -> ";
            $params = json_encode($params);
            $sql = "update ext_events set ex_params = :ex_params, updated = CURRENT_TIMESTAMP() where event_id = :event_id limit 1";
            $db -> query($sql, array('ex_params' => $params, 'event_id' => $event_id));
            if ($db -> affectedRows() > 0) {
                $func_key = Functions::get_unique_key_of_function("Event::get_event", array($event_id));
                $oCache = new CacheMemcache();
                $oCache->delData($func_key);
                return true;
            }
            else
                return false;
        } else {
             echo "event params not found  {$event_id}  -> ";
            $event = array('html' => '', 'video_url' => '', 'hashtag' => '', 'banner_url' => '', 'event_id' => $event_id, 'categories' => '', 'tags' => '');
            $event['ex_params'] = array($p);
            Event::insert_event_ext($event);

            if (is_array($obj)) {
                echo "event params not found -> refetch by jatin -> {$event_id}  -> ";
                update_ext_event_params($event_id, $obj);
            }
            return true;
        }
    } catch (Exception $e) {
        echo $e->getMessage();
    }
}

function log_facebook_errors($process_name, $end_point, $request_data, $response) {
    //print_debug($end_point, $response, 1);
    $log = LOG_PATH . '/facebook-errors.txt';
    $fp = fopen($log, "a");
    fwrite($fp, date('Y-m-d H:i:s', time()) . "\t" . $process_name . "\t" . $end_point . "\t" . $request_data . "\t" . $response . "\n");
    fclose($fp);
}

function log_facebook_calls($mode, $query)
{
    $log=LOG_PATH.'/facebook-call.txt';
    $fp = fopen($log,"a");
    fwrite($fp,date('Y-m-d H:i:s',time()). "\t".$mode . "\t". $query."\n");
    fclose($fp);
}

function fetch_events_by_friends($access_token) {
    $friends = fetch_friends($access_token);
    print_debug("Friends", count($friends), 1); 
    if($friends === -1) return -1;
    $events = array();
    if($friends) {
        $events = fetch_events_by_ids($friends, $access_token);
        if($events) return $events;
    }
    return $events;
}

function fetch_friends($access_token) {
    $graph_url=API::sfacebook."/me/friends?limit=5000&fields=id&access_token={$access_token}";
    $json = Functions::get_data($graph_url);
    $friends = json_decode($json, true);
    if(isset($events['error']['code'])){
        if($events['error']['code'] == 190) return -1; 
        if($events['error']['code'] == 17) sleep(5); 
        return array();
    }
    else if($friends){
        if($friends['data']) {
            $friends = array_map(function ($ar) {return $ar['id'];}, $friends['data']);
            return $friends;
        }
    }
    return array();
}

function fetch_events_by_ids($facebook_ids, $access_token) {
    if(trim($access_token) == '') return false;

    $batched_request = array();
    $chunk_of_friends = array_chunk($facebook_ids, 50);
    foreach ($chunk_of_friends as $frnd_chunk) {
        $ids_str = implode(",", $frnd_chunk);
        $batched_request[] = array("method" => "GET", "relative_url" => "?ids={$ids_str}&fields=events.since(today).limit(20).fields(id,start_time)");        
    }

    $graph_url = API::sfacebook."/?access_token=" . $access_token;

    $fields_string = 'batch='.urlencode(json_encode($batched_request));    
    
    $ch = curl_init();
    curl_setopt($ch,CURLOPT_URL,$graph_url);
    curl_setopt($ch,CURLOPT_POST,1);
    curl_setopt($ch,CURLOPT_POSTFIELDS,$fields_string);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $data = json_decode($response,true); unset($response);

    if (isset($data['error'])) {
        if($data['error']['code'] == 190) return false; 
        log_facebook_errors("facebook-to-db", $graph_url, $fields_string, json_encode($data));
        return false;
    }

    $events = array();
    if($data) {
        foreach($data as $d) {
            if($d['code']==200){
                $body = json_decode($d['body'], true);
                foreach ($body as $key => $value) {
                    if(isset($value['events'])) {
                        foreach ($value['events']['data'] as $e) {
                            $events[$e['id']] = $e;
                        }
                    }
                }
            }
        }
    } 
    return $events;
}

function getDomain($url){
    $pieces = parse_url($url);
    $domain = isset($pieces['host']) ? $pieces['host'] : '';
    if(preg_match('/(?P<domain>[a-z0-9][a-z0-9\-]{1,63}\.[a-z\.]{2,6})$/i', $domain, $regs)){
        return $regs['domain'];
    }
    return FALSE;
}

function fetch_events_by_account($facebook_id, $access_token) {
    $graph_url = API::sfacebook."/{$facebook_id}/events?limit=1000&since=today&fields=id,start_time&access_token={$access_token}";
    
    $list = array();
    for ($i=0; $i < 10; $i++) { 
        $json = Functions::get_data($graph_url);
        $events = json_decode($json, true);
        if(isset($events['error']['code'])){
            if($events['error']['code'] == 190) return -1; 
            if($events['error']['code'] == 17) sleep(5); 
            break;
        }
        else if($events){
            $list = array_merge($list, $events['data']);
            if(isset($events['paging']['next'])) {
                $graph_url = $events['paging']['next'];
            } else break;
        } else break;
    }

    return $list;
}

function fetch_pages_events($facebook_id, $access_token) {
    $graph_url=API::sfacebook."/{$facebook_id}?fields=accounts.fields(events.limit(1000).fields(id,start_time))&access_token={$access_token}";
    $json = @file_get_contents($graph_url,0,null,null);
    
    $data = json_decode($json, true);
    $events=array();
    if(isset($data['accounts'])){
        foreach ($data['accounts']['data'] as $acc) {
            if(isset($acc['events']['data'])){
                foreach ($acc['events']['data'] as $event) {
                    $events[] = $event;
                }   
            }
        }
    }
    return $events;
}

function next_facebook_user($user_id)
{
    $db=new DB();
    $sql="select * from app_facebook where 
                user_id = :user_id limit 1";
    $db->query($sql, array('user_id' => $user_id));
    $temp = $db->fetchAssoc();
    if($temp) return $temp;
    else return false;
}

function flag_facebook_user($id)
{
    $db=new DB('main');
    $sql="update app_facebook set 
                            expired='1',
                            updated_on=CURRENT_TIMESTAMP()
                            where
                            id=:id limit 1";
    $db->query($sql, array('id'=>$id));
    return true;
}

function get_permissions($access_token)
{
    $graph_url = API::sfacebook."/me/permissions?access_token=" . $access_token;
    $response = @file_get_contents($graph_url);
    $permissions = json_decode($response, true);
    if(isset($permissions['error'])) 
        return false;
    else {
        if($permissions['data']) {
            $permissions = array_map(function ($ar) { if($ar['status'] == "granted") return $ar['permission']; },  $permissions['data']);
            return $permissions;    
        }
    }
    return false;
}

function insert_event_db($document)
{
    $db=new DB();
    $sql="replace into scheduler_eid_store set ".DB::queryBuilder($document);
    //echo $sql;
    $db->query($sql,$document);
} 

function array_merge_unique($destination, $source) {
    foreach ($source as $value) {
        $destination[$value['id']] = $value;
    }
    return $destination;
}

function get_cities($last_city_id) {
    $db = new DB("replica");
    $sql = "select * from app_cities where id > :last_city_id and country in ('United States','Canada','United Kingdom','Ireland','Australia','New Zealand','Denmark','Austria','Switzerland','Norway','Spain','Sweden','Belgium','Poland','Netherlands','Germany','Finland','France','Czech Republic','Italy') order by id asc limit 5";
    $db->query($sql, array("last_city_id" => $last_city_id));
    $result = $db->fetchList();
    if($result)
        return $result;
    else return false;
}

function fetch_events_from_ticketmaster($params) {
    $result = array('events' => array(), 'has_more_events' => 0);

    $curl = curl_init();
    $apibase = "http://app.ticketmaster.com/discovery/v2/events.json";

    $url = urldecode($apibase.'?'.http_build_query($params));

    //$url = "https://app.ticketmaster.com/discovery/v2/events?apikey=GFG4iGtSTx8mEaYjQX97TwqFwwjGRQUc&latlong=51.0932850000,4.3733500000&locale=*&size=1";
    echo " -------> fetching url is -> " . $url . "\n";
    /*print_r($url);
            exit(0);*/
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

function calculate_timezone($local, $utc) {
    $time_diff = strtotime($local) - strtotime($utc);
    $time_diff = $time_diff / 3600; 
    
    $sign = "+"; if($time_diff < 0) $sign = '-';
    $time_diff = abs($time_diff);

    $hour = (int) $time_diff;
    $hour = str_pad($hour, 2, '0', STR_PAD_LEFT);

    $min = (int) (($time_diff - $hour) * 60);
    $min = str_pad($min, 2, '0', STR_PAD_LEFT);
    
    $timezone = $sign . $hour . ':' . $min;
    return $timezone;
}


function get_country($country_code) {
    $db = new DB('replica');
    $sql = "select distinct(country) as country from app_cities where country_code = :country_code limit 1";
    $db->query($sql, array('country_code' => $country_code));
    $result = $db->fetchAssoc();
    if($result) return $result['country']; 
    else return '';
}

function detect_action($event_id, $event) {
    $db = new DB();
    $sql = "(select id, updated_time, autoUpdate from events where event_id = :event_id)
            union 
            (select id, updated_time, 0 as autoUpdate from eventsold where event_id = :event_id)";
    $db->query($sql, array("event_id" => $event_id));
    $result = $db->fetchAssoc();
    if($result) {
        if ($result['id'] > 0) {
            if ($result['autoUpdate'] == 0)
                return false; //do nothing
            if (strtotime($result['updated_time']) >= strtotime($event['updated_time']))
                return false; //do nothing 
            else
                return DB::UPDATE;
        }
        else
            return DB::INSERT;
    }
    return DB::INSERT;
}

function find_organizer_page($facebook_username) {
    $facebook_username = trim($facebook_username, "/");
    if(!preg_match('/^[a-z\d.]{5,}$/i', $facebook_username)) return '';
    $db = new DB();
    $sql = "select name, facebook_id from app_organizers where facebook_username = :facebook_username limit 1";
    $db->query($sql, array('facebook_username' => $facebook_username));
    $result = $db->fetchAssoc();
    if($result) return $result; 
    else {  
        import_organizer_page($facebook_username);
        $db->query($sql, array('facebook_username' => $facebook_username));
        $result = $db->fetchAssoc();
        if($result) return $result;             
    }
    return '';
}

function get_event_status_from_source_id($affiliate_id, $source_event_id) {
    $db = new DB();
    
    $sql = "SELECT * FROM app_source_to_event_links 
            WHERE
                affiliate_id = :affiliate_id AND source_event_id = :source_event_id 
            LIMIT 1";
    
    $db->query($sql, array('affiliate_id' => $affiliate_id, 'source_event_id' => $source_event_id));
    $result = $db->fetchAssoc();
    if($result) return $result;
    else return false;
}

function is_city_exist($city, $region_code, $country) {
    $db = new DB();
    
    $sql = "SELECT * FROM app_cities 
            WHERE
                city = :city AND region_code = :region_code AND country = :country
            LIMIT 1";
    
    $db->query($sql, array('city' => $city, 'region_code' => $region_code, 'country' => $country));
    $result = $db->fetchAssoc();
    if($result) return $result;
    else return false;
}

function link_event_id_source_id($affiliate_id, $source_event_id, $event_id) {
    $db = new DB();
    $param = array(
        'affiliate_id' => $affiliate_id,
        'source_event_id' => $source_event_id,
        'event_id' => $event_id
        );
    
    $sql = "REPLACE INTO app_source_to_event_links set " . DB::queryBuilder($param);

    $db -> query($sql, $param);
    if($db->affectedRows() > 0) {
        return $db -> insertID();
    }
    else return 0;      
}
function import_organizer_page($facebook_username) {
    $api = "https://allevents.in/api/index.php/organizer/web/import_profile";
    $data = '{"data":"http://facebook.com/'.$facebook_username.'"}';
    $result = Functions::get_data_post($api, $data);
    return true;
}

function log_ticket_data($event, $status, $params="", $end_url=""){
    /*$ticket_url = strtok($event['ticket_url'],'?');
    $ticket_domain = getDomain($ticket_url);

    $db = new DB();
    $param = array('event_id' => $event['event_id'], 'ticket_url' => $ticket_url, 'domain' => $ticket_domain, 'status' => $status, 'params' => $params, 'end_url' => $end_url);

    $sql = "insert into external_ticket_logs set " . DB::queryBuilder($param) . ", created_on = CURRENT_TIMESTAMP, updated_on = CURRENT_TIMESTAMP";

    $db -> query($sql, $param);
    if($db->affectedRows() > 0) {
        return $db -> insertID();
    }
    else return 0;*/
}

function detect_action_existing($event_id) {
    $event = Event::get_event($event_id);
    $event = Event::decode_event_database_v2($event);
    if (!$event) {
        echo "\n event iss past\n";
        return false;
    }
    /*if ($event['spam']) {
        print_debug("Skipping"," {$event_id} - event sppmed already", 1, "blue_bg");
    }*/
    if ($event['affiliate_id'] != 21 || $event['spam']) {
        return false;
    }
    if (isset($event['params']['last_updated_from_source']) && $event['params']['last_updated_from_source'] != '') {
        $current_time = time();
        $last_updated_from_source = $event['params']['last_updated_from_source'];
        //$last_updated_from_source = strtotime("2020-03-27 06:23:35");
        $default_check = 86400 * 3; // 3days duration
        $diff = $current_time - $last_updated_from_source;
        //print_r(array('diff ' => $diff, 'last_updated_from_source' => $last_updated_from_source ,'cureent' => $current_time));
        if ($diff >= $default_check){
            echo "\n **** old updated event ->Go and update \n";
            return true; 
        }else{
            echo "\n already updated -> no needs to update\n";
            return false;
        }
    }else{
        echo "\n event updating first time \n";
        return true;
    }
}