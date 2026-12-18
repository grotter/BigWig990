#!/bin/sh
rsync -av . ec2-user@utility.calacademy.org:/var/www/html/grotter/bigwig990/ --exclude=".*" --exclude="*.sh" --exclude="data"
