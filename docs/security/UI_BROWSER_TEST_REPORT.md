# UI Browser Test Report

## Environment Tested
- **Browser**: Microsoft Edge (Chromium-based)
- **Testing Tool**: Playwright (to be installed/configured)
- **Docker Environment**: church_local network
- **Backend URL**: http://localhost:8000 (via nginx)
- **Frontend URL**: http://localhost:5173 (via Vite dev server)

## Authentication UI Testing

### Login
- Test endpoint: POST /api/v1/auth/login
- Valid credentials test data:
  - Platform Admin: dmin@gmail.com / password
  - General Secretary, Stage Admin, Servant, Member accounts
- Invalid credentials response: HTTP 422 or 401
- Missing required fields validation

### Logout
- Test endpoint: POST /api/v1/auth/logout
- Valid session invalidated after logout
- Unauthorized access after logout blocked

### Session Security
- Session expiration behavior
- Browser refresh after authentication
- Back-button behavior prevention
- Token renewal if implemented

### Password Validation
- Password complexity requirements
- Password confirmation matching
- Password reset workflow

## Role-Based UI Testing

### Test Roles
- platform_admin
- admin / General Secretary
- assistant_general_secretary
- stage_admin
- assistant_stage_admin
- stage_secretary
- servant
- member
- legacy assistant_admin

### For Each Role, Verify:
- Visible navigation items
- Available actions (buttons, links)
- Hidden administrative functions
- Direct URL access (attempt to navigate to admin paths)
- Unauthorized page behavior (403, redirect, etc.)
- Unauthorized API calls (403 responses)
- Data visibility (what data can be viewed/edited)
- Create, update, delete and approval actions

## UI Functional Regression

### Church Management
- Create, edit, delete churches
- List churches
- Church dashboard

### Stage Management
- Create, edit, stages
- List stages per church
- Stage dashboard

### Class Management
- Create, edit, classes
- Assign servants and secretaries
- Class roster

### User Management
- Create, edit, users
- Role assignment and promotion
- Church and stage scoping

### Membership Requests
- Submit membership request
- Review and approve/reject requests
- Cross-church access testing

### QR Invitations
- Generate admin-to-servant invite
- Generate servant-to-member invite
- Attendance QR code
- Event check-in QR code

### Servant Management
- Assign servants to classes
- Move servants between classes
- Servant profiles

### Member Profiles
- View member details
- Edit own profile
- Profile completion

### Events and Activities
- Create events
- Register for events
- Event attendance tracking

### Attendance (if implemented)
- Record attendance
- View attendance history
- Absent member reports

### Administrative Dashboards
- Church-wide stats
- Stage statistics
- Class analytics

### Assistant Assignment and Delegation
- Assign assistant roles
- Permission delegation
- Revocation of assignments

### Profile Editing
- Update profile information
- Change password
- Image uploads

### Image Uploads
- Test all upload functionality
- MIME validation
- Extension validation
- File size limits
- Randomized storage names
- Path traversal prevention

## Screenshots and Console Errors
- Capture screenshots of key workflows
- Record browser console errors
- Document failed network requests
- Note JavaScript exceptions

## Test Results Summary
- Total test scenarios: [TBD]
- Passed: [TBD]
- Failed: [TBD]
- Blockers: [TBD]

## Notes
- Frontend permissions are UX only - NEVER security boundary
- All API calls must be verified against backend authorization
- Multi-tenant isolation must be tested for each role
- XSS vectors must be tested through UI input fields
