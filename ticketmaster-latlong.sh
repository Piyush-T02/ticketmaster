#!/bin/bash
cd /var/www/html/beta/protected/cron/affiliates/ticketmaster/
run=`ps aux | grep fetch-events-from-ticketmaster-by-latlong.php | grep -v 'grep' | wc -l`;
if [ $run -lt 4 ]; then
	echo "starting ticketmaster latlong importer";
	php fetch-events-from-ticketmaster-by-latlong.php > ticketmaster-latlong.txt
else
	echo "skipping. script is already running!";
fi
