<?php

// phpcs:disable Generic.NamingConventions.UpperCaseConstantName.ClassConstantNotUpperCase
namespace Miraheze\CreateWiki;

/**
 * A class containing constants representing the names of configuration variables,
 * to protect against typos.
 */
class ConfigNames {

	public const string AdditionalDomains = 'CreateWikiAdditionalDomains';

	public const string AIThreshold = 'CreateWikiAIThreshold';

	public const string AutoApprovalFilter = 'CreateWikiAutoApprovalFilter';

	public const string CacheDirectory = 'CreateWikiCacheDirectory';

	public const string CacheType = 'CreateWikiCacheType';

	public const string CannedResponses = 'CreateWikiCannedResponses';

	public const string Categories = 'CreateWikiCategories';

	public const string ClosedReasonOptions = 'CreateWikiClosedReasons';

	public const string Collation = 'CreateWikiCollation';

	public const string Containers = 'CreateWikiContainers';

	public const string DatabaseClusters = 'CreateWikiDatabaseClusters';

	public const string DatabaseClustersInactive = 'CreateWikiDatabaseClustersInactive';

	public const string DatabaseSuffix = 'CreateWikiDatabaseSuffix';

	public const string DisallowedSubdomains = 'CreateWikiDisallowedSubdomains';

	public const string EmailNotifications = 'CreateWikiEmailNotifications';

	public const string EnableManageInactiveWikis = 'CreateWikiEnableManageInactiveWikis';

	public const string EnableRESTAPI = 'CreateWikiEnableRESTAPI';

	public const string InactiveExemptExpiryOptions = 'CreateWikiInactiveExemptExpiryOptions';

	public const string InactiveExemptReasonOptions = 'CreateWikiInactiveExemptReasonOptions';

	public const string NotificationEmail = 'CreateWikiNotificationEmail';

	public const string OpenAIConfig = 'CreateWikiOpenAIConfig';

	public const string PersistentModelFile = 'CreateWikiPersistentModelFile';

	public const string Purposes = 'CreateWikiPurposes';

	public const string RenameRedirectDays = 'CreateWikiRenameRedirectDays';

	public const string RequestCountWarnThreshold = 'CreateWikiRequestCountWarnThreshold';

	public const string ShowBiographicalOption = 'CreateWikiShowBiographicalOption';

	public const string SQLFiles = 'CreateWikiSQLFiles';

	public const string StateDays = 'CreateWikiStateDays';

	public const string Subdomain = 'CreateWikiSubdomain';

	public const string UseClosedWikis = 'CreateWikiUseClosedWikis';

	public const string UseEchoNotifications = 'CreateWikiUseEchoNotifications';

	public const string UseExperimental = 'CreateWikiUseExperimental';

	public const string UseInactiveWikis = 'CreateWikiUseInactiveWikis';

	public const string UseJobQueue = 'CreateWikiUseJobQueue';

	public const string UsePrivateWikis = 'CreateWikiUsePrivateWikis';

	/**
	 * RequestWiki config
	 */

	public const string RequestWikiConfirmAgreement = 'RequestWikiConfirmAgreement';

	public const string RequestWikiConfirmEmail = 'RequestWikiConfirmEmail';

	public const string RequestWikiMinimumLength = 'RequestWikiMinimumLength';
}
