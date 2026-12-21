#!/bin/bash
docker exec church_postgres psql -U postgres -d church_management_test -c "SELECT current_database(), current_user;" 2>&1