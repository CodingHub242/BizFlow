import { Injectable, inject } from '@angular/core';
import { environment } from '../../../environments/environment';
import { FacebookSdkService } from '../../core/services/facebook-sdk.service';

export type WhatsAppSignupMode = 'standard' | 'coexistence';

export interface WhatsAppSignupResult {
  code: string;
  wabaId: string;
  phoneNumberId: string;
  businessId?: string;
  onboardingMode: WhatsAppSignupMode;
  signupEvent: string;
}

interface MetaSessionData {
  waba_id?: string;
  phone_number_id?: string;
  business_id?: string;
  error_message?: string;
  current_step?: string;
}

interface MetaSignupEvent {
  type?: string;
  event?: string;
  data?: MetaSessionData;
}

@Injectable({
  providedIn: 'root',
})
export class WhatsAppEmbeddedSignupService {
  private readonly facebookSdk = inject(FacebookSdkService);
  private readonly signupTimeout = 180_000;

  initialize(): Promise<void> {
    return this.facebookSdk.loadSdk();
  }

  launch(mode: WhatsAppSignupMode): Promise<WhatsAppSignupResult> {
    return this.facebookSdk.getFacebookSdk().then((fb) => {
      return new Promise((resolve, reject) => {
        let authorizationCode: string | null = null;
        let sessionData: MetaSessionData | null = null;
        let signupEvent: string | null = null;
        let settled = false;

        const cleanup = () => {
          window.removeEventListener('message', handleMessage);
          window.clearTimeout(timeout);
        };

        const fail = (message: string) => {
          if (settled) return;

          settled = true;
          cleanup();
          reject(new Error(message));
        };

        const completeIfReady = () => {
          if (
            settled ||
            !authorizationCode ||
            !sessionData ||
            !signupEvent
          ) {
            return;
          }

          if (!sessionData.waba_id || !sessionData.phone_number_id) {
            fail(
              'Meta did not return the required WhatsApp account details.'
            );
            return;
          }

          const actualMode: WhatsAppSignupMode =
            signupEvent === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'
              ? 'coexistence'
              : 'standard';

          if (actualMode !== mode) {
            fail(
              'The completed WhatsApp onboarding type does not match the selected connection type. Please try again.'
            );
            return;
          }

          settled = true;
          cleanup();

          resolve({
            code: authorizationCode,
            wabaId: sessionData.waba_id,
            phoneNumberId: sessionData.phone_number_id,
            businessId: sessionData.business_id,
            onboardingMode: actualMode,
            signupEvent,
          });
        };

        const handleMessage = (event: MessageEvent) => {
          try {
            const origin = new URL(event.origin);

            if (
              origin.protocol !== 'https:' ||
              !(
                origin.hostname === 'facebook.com' ||
                origin.hostname.endsWith('.facebook.com')
              )
            ) {
              return;
            }
          } catch {
            return;
          }

          let message: MetaSignupEvent;

          try {
            message =
              typeof event.data === 'string'
                ? JSON.parse(event.data)
                : event.data;
          } catch {
            return;
          }

          if (
            !message ||
            typeof message !== 'object' ||
            message.type !== 'WA_EMBEDDED_SIGNUP'
          ) {
            return;
          }

          if (message.event === 'CANCEL') {
            fail('WhatsApp onboarding was cancelled.');
            return;
          }

          if (message.event === 'ERROR') {
            fail(
              message.data?.error_message ||
              'Meta reported an error during WhatsApp onboarding.'
            );
            return;
          }

          if (
            message.event === 'FINISH' ||
            message.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'
          ) {
            sessionData = message.data ?? {};
            signupEvent = message.event;
            completeIfReady();
          }
        };

        const timeout = window.setTimeout(() => {
          fail('WhatsApp onboarding timed out. Please try again.');
        }, this.signupTimeout);

        window.addEventListener('message', handleMessage);

        const extras: {
          version: string;
          featureType?: string;
        } = {
          version: environment.meta.embeddedSignupVersion,
        };

        if (mode === 'coexistence') {
          extras.featureType = 'whatsapp_business_app_onboarding';
        }

        try {
          fb.login(
            (response) => {
              const code = response.authResponse?.code;

              if (!code) {
                fail(
                  'Meta authorization did not return a code. ' +
                  'Check the Facebook Login callback and configuration.'
                );
                return;
              }

              authorizationCode = code;
              completeIfReady();
            },
            {
              config_id: environment.meta.configId,
              response_type: 'code',
              override_default_response_type: true,
              extras,
            }
          );
        } catch {
          fail('Unable to launch Meta Embedded Signup.');
        }
      });
    });
  }
}
