import { CommonModule } from '@angular/common';
import { Component, OnInit, inject,ChangeDetectorRef } from '@angular/core';
import { finalize,firstValueFrom  } from 'rxjs';
import {
  EngageService,
  EngageWhatsAppAccount,
  EngageWhatsAppNumber,WhatsAppHistorySyncResult
} from '../../../../core/services/engage.service';
import { FacebookSdkService } from '../../../../core/services/facebook-sdk.service';
import { environment } from '../../../../../environments/environment';
import {WhatsAppEmbeddedSignupService,WhatsAppSignupMode,WhatsAppSignupResult} from '../../../../core/services/whatsapp-embedded-signup.service';
import { HttpErrorResponse } from '@angular/common/http';

@Component({
  selector: 'app-whatsapp-accounts',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './whatsapp-accounts.component.html',
  styleUrl: './whatsapp-accounts.component.scss',
})
export class WhatsappAccountsComponent implements OnInit {
  private readonly engageService = inject(EngageService);
  private readonly cdr = inject(ChangeDetectorRef);
  private readonly facebookSdk = inject(FacebookSdkService);

  private readonly embeddedSignup = inject(WhatsAppEmbeddedSignupService);

  historySyncStates: Record<number, WhatsAppHistorySyncResult> = {};

  facebookSdkReady = false;
  connectingMode: WhatsAppSignupMode | null = null;

  pendingSignupResult: WhatsAppSignupResult | null = null;

  accounts: EngageWhatsAppAccount[] = [];

  loading = false;
  errorMessage = '';
  successMessage = '';

  currentPage = 1;
  lastPage = 1;
  totalAccounts = 0;

  busyAction = '';

  ngOnInit(): void {
    this.loadAccounts();
     this.initializeFacebookSdk();//initialize the Facebook SDK when the component is initialized
  }

  private async initializeFacebookSdk(): Promise<void> {
    try {
      await this.embeddedSignup.initialize();

      this.facebookSdkReady = true;
      this.cdr.detectChanges();

     // console.log('WhatsApp Embedded Signup is ready.');
    } catch (error) {
    //  console.error('WhatsApp SDK initialization failed:', error);

      this.errorMessage =
        'Unable to initialize WhatsApp connection. Please refresh and try again.';

      this.cdr.detectChanges();
    }
  }

async connectWhatsApp(mode: WhatsAppSignupMode): Promise<void> {
  if (!this.facebookSdkReady || this.connectingMode) {
    return;
  }

  this.clearMessages();
  this.pendingSignupResult = null;
  this.connectingMode = mode;

  try {
    // Step 1: Complete Meta Embedded Signup.
    const result = await this.embeddedSignup.launch(mode);

    this.pendingSignupResult = result;

    // Step 2: Exchange the code and save the account through Laravel.
    const response = await firstValueFrom(
      this.engageService.connectWhatsApp({
        code: result.code,
        waba_id: result.wabaId,
        phone_number_id: result.phoneNumberId,
        business_id: result.businessId ?? null,
        onboarding_mode: result.onboardingMode,
        signup_event: result.signupEvent,
      })
    );

    // Step 3: Refresh the connected accounts.
    this.loadAccounts();

    this.successMessage =
      response.message || 'WhatsApp account connected successfully.';

    this.pendingSignupResult = null;

    this.cdr.detectChanges();

  } catch (error) {
    console.error('WhatsApp connection failed:', error);

    if (error instanceof HttpErrorResponse) {
    this.errorMessage =
      error.error?.message ||
      `WhatsApp connection failed (HTTP ${error.status}).`;

      this.cdr.detectChanges();
  } else {
    this.errorMessage =
      error instanceof Error
        ? error.message
        : 'WhatsApp connection failed. Please try again.';
  }

    // this.errorMessage =
    //   error instanceof Error
    //     ? error.message
    //     : 'WhatsApp connection failed. Please try again.';

      this.cdr.detectChanges();

  } finally {
    this.connectingMode = null;
    this.cdr.detectChanges();
  }
}

  loadAccounts(page = this.currentPage): void {
  this.loading = true;
  this.errorMessage = '';
  this.successMessage = '';

  this.engageService
    .getWhatsAppAccounts(page, 20)
    .pipe(finalize(() => (this.loading = false)))
    .subscribe({
      next: (response) => {
        this.loading = false;
        const pagination = response?.data;

        this.accounts = pagination?.data ?? [];
       // console.log(this.accounts);
        this.currentPage = pagination.current_page;
        this.lastPage = pagination.last_page;
        this.totalAccounts = pagination.total;
       

        this.cdr.detectChanges();
      },
      error: (error) => {
        this.loading = false;
        this.errorMessage =
          error?.error?.message ??
          'Unable to load WhatsApp accounts. Please try again.';

        this.cdr.detectChanges();
      },
    });
}

  setDefaultNumber(number: EngageWhatsAppNumber): void {
    if (number.is_default || number.status !== 'active') {
      return;
    }

    this.busyAction = `default-${number.id}`;
    this.clearMessages();

    this.engageService
      .setDefaultWhatsAppNumber(number.id)
      .pipe(finalize(() => (this.busyAction = '')))
      .subscribe({
        next: () => {
          this.loading = false;
          this.successMessage = 'Default WhatsApp number updated.';
          this.loadAccounts(this.currentPage);

          this.cdr.detectChanges();
        },
        error: (error) => {
          this.loading = false;
          this.errorMessage =
            error?.error?.message ??
            'Unable to set the default WhatsApp number.';

          this.cdr.detectChanges();
        },
      });
  }

  toggleAccountStatus(account: EngageWhatsAppAccount): void {
    const newStatus =
      account.status === 'active' ? 'inactive' : 'active';

    this.busyAction = `account-${account.id}`;
    this.clearMessages();

    this.engageService
      .updateWhatsAppAccountStatus(account.id, newStatus)
      .pipe(finalize(() => (this.busyAction = '')))
      .subscribe({
        next: () => {
          this.successMessage = `WhatsApp account ${newStatus === 'active' ? 'activated' : 'deactivated'} successfully.`;
          this.loadAccounts(this.currentPage);

          this.cdr.detectChanges();
        },
        error: (error) => {
          this.errorMessage =
            error?.error?.message ??
            'Unable to update the WhatsApp account status.';

          this.cdr.detectChanges();
        },
      });
  }

  toggleNumberStatus(number: EngageWhatsAppNumber): void {
    const newStatus =
      number.status === 'active' ? 'inactive' : 'active';

    this.busyAction = `number-${number.id}`;
    this.clearMessages();

    this.engageService
      .updateWhatsAppNumberStatus(number.id, newStatus)
      .pipe(finalize(() => (this.busyAction = '')))
      .subscribe({
        next: () => {
          this.successMessage = `WhatsApp number ${newStatus === 'active' ? 'activated' : 'deactivated'} successfully.`;
          this.loadAccounts(this.currentPage);

          this.cdr.detectChanges();
        },
        error: (error) => {
          this.errorMessage =
            error?.error?.message ??
            'Unable to update the WhatsApp number status.';

          this.cdr.detectChanges();
        },
      });
  }

  previousPage(): void {
    if (this.currentPage > 1) {
      this.loadAccounts(this.currentPage - 1);
    }
  }

  nextPage(): void {
    if (this.currentPage < this.lastPage) {
      this.loadAccounts(this.currentPage + 1);
    }
  }

  trackAccount(
    _index: number,
    account: EngageWhatsAppAccount
  ): number {
    return account.id;
  }

  trackNumber(
    _index: number,
    number: EngageWhatsAppNumber
  ): number {
    return number.id;
  }

  getNumberCount(account: EngageWhatsAppAccount): number {
    return account.numbers?.length ?? 0;
  }

  private clearMessages(): void {
    this.errorMessage = '';
    this.successMessage = '';
  }

  canSyncHistory(number: EngageWhatsAppNumber): boolean {
  return (
    number.status === 'active' &&
    number.onboarding_mode === 'coexistence' &&
    number.is_on_biz_app === true &&
    number.platform_type === 'CLOUD_API'
  );
}

requestHistorySync(number: EngageWhatsAppNumber): void {
  if (!this.canSyncHistory(number)) {
    return;
  }

  if (this.busyAction === `history-${number.id}`) {
    return;
  }

  const existingState = this.historySyncStates[number.id];

  if (existingState?.already_attempted) {
    this.errorMessage =
      'A history synchronization request has already been attempted for this number.';
    return;
  }

  this.clearMessages();
  this.busyAction = `history-${number.id}`;

  this.engageService
    .requestWhatsAppHistorySync(number.id)
    .pipe(
      finalize(() => {
        this.busyAction = '';
        this.cdr.detectChanges();
      })
    )
    .subscribe({
      next: (response) => {
        const result = response.data;

        this.historySyncStates[number.id] = result;

        if (result.status === 'failed') {
          this.errorMessage =
            result.error ||
            'Meta rejected the history synchronization request.';
        } else if (result.status === 'unknown') {
          this.errorMessage =
            'The request outcome could not be confirmed. It will not be submitted again automatically.';
        } else if (result.already_attempted) {
          this.successMessage =
            'A history synchronization request was already attempted for this number. No duplicate request was sent.';
        } else {
          this.successMessage =
            'History synchronization request submitted. WhatsApp history will be processed as Meta delivers it.';
        }

        this.cdr.detectChanges();
      },
      error: (error) => {
        this.errorMessage =
          error?.error?.message ||
          'Unable to request WhatsApp history synchronization.';

        this.cdr.detectChanges();
      },
    });
}

//   async testFacebookSdk(): Promise<void> {
//   try {
//     const fb = await this.facebookSdk.getFacebookSdk();

//     console.log('Facebook SDK loaded successfully:', fb);
//     console.log('Meta App ID:', environment.meta.appId);

//   } catch (error) {
//     console.error('Facebook SDK loading failed:', error);
//   }
// }
}
