# Project Rules Index

Before planning or editing, find the row whose globs match the file's path and read that rule file.

| Applies to | Rule file |
| --- | --- |
| ** (creating or removing a worktree) | .ai/rules/workspaces.md |
| app/**/{*Payment*,*Refund*}.php, app/**/{*Order*,*Cart*,*Checkout*}.php, app/**/{*Provision*,*Enrollment*,*Revok*,OrderStatusUpdateListener}.php, app/**/{*Wallet*,*Gift*,CampaignEventSubscriber,*CampaignAllocation*,*ThresholdReward*}.php | .ai/rules/app.md |
| app/Http/Controllers/Api/**, app/Data/** | .ai/rules/api-docs.md |
| app/Data/** | .ai/rules/data.md |
| app/Data/** | .ai/rules/jalali-mutation-dates.md |
| app/Enums/**, app/Policies/** | .ai/rules/permissions.md |
| database/migrations/** | .ai/rules/migrations.md |
| app/Models/**, app/Models/User.php | .ai/rules/models.md |
| routes/Api/** | .ai/rules/routing.md |
| tests/Feature/Api/V1/Shop/Sale/** | .ai/rules/sale.md |
| app/Subscribers/** | .ai/rules/subscribers.md |
| app/Actions/Admin/**, app/Jobs/**, app/Listeners/**, app/Observers/**, app/Services/**, app/Enums/System/**, config/**, tests/Architecture/** | .ai/rules/storefront-cache.md |
| app/**/{*Order*,*Enrollment*,*Provision*}.php, app/Listeners/OrderStatusUpdateListener.php, app/Jobs/Provisioning/**, tests/** | .ai/rules/lifecycle-handoff.md |
| tests/** | .ai/rules/tests.md |
| app/Services/ImportExport/**, app/Actions/Admin/ImportExport/**, app/Http/Controllers/Api/Admin/ImportExport/** | .ai/rules/import-export.md |
