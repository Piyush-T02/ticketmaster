#!/bin/bash
cd /var/www/html/beta/protected/cron/affiliates/ticketmaster/
run=`ps aux | grep fetch-events-from-ticketmaster.php | grep -v 'grep' | wc -l`;
if [ $run -lt 1 ]; then
	echo "starting eventbrite importer";
	php fetch-events-from-ticketmaster.php > ticketmaster-auto.txt
else
	echo "skipping. script is already running!";
fi
